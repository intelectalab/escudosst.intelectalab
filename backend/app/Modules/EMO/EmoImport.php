<?php

namespace App\Modules\EMO;

use App\Core\Http\ApiProblem;
use App\Core\Support\UploadGuard;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\WorkerRules;
use App\Modules\TRB\SheetReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Importar la sábana de resultados que envía una clínica (ESC-EMO-05), con sus propias columnas:
 *  POST /emo/results/import/preview   {file, map?, exam_type?, clinic_name?} revisa fila por fila sin guardar nada
 *  POST /emo/results/import           {…, results?: columnas que se guardan como resultados} registra solo las filas válidas
 *
 * Cada fila pasa por el mismo registro que hace el médico a mano: lo clínico va solo a la base médica y a la principal pasa la
 * aptitud con su vigencia y sus restricciones. El Excel no se guarda, porque trae datos clínicos: quedan su nombre, su huella y
 * el resultado por fila sin datos de salud. Volver a cargar el mismo archivo no duplica nada (trabajador + tipo + fecha).
 */
class EmoImport extends EmoClinicalController
{
    public const VERSION = 'EMO-R1';

    private const MAX_ROWS = 500;

    /** Campo => [título en pantalla, títulos con los que las clínicas suelen nombrarlo (sin tildes)]. */
    private const FIELDS = [
        'document' => ['Documento del trabajador', ['numero de documento', 'nro documento', 'nro de documento', 'n° documento', 'documento', 'dni', 'doc identidad', 'documento de identidad', 'num doc']],
        'exam_type' => ['Tipo de examen', ['tipo de examen', 'tipo examen', 'tipo de emo', 'tipo emo', 'tipo de evaluacion', 'perfil']],
        'exam_on' => ['Fecha del examen', ['fecha del examen', 'fecha de examen', 'fecha examen', 'fecha emo', 'fecha de atencion', 'fecha de evaluacion', 'fecha']],
        'fitness' => ['Aptitud', ['aptitud', 'aptitud medica', 'resultado de aptitud', 'condicion', 'condicion de aptitud', 'conclusion', 'resultado']],
        'valid_until' => ['Vigencia', ['vigencia', 'vigente hasta', 'fecha de vencimiento', 'vencimiento', 'fecha vencimiento', 'valido hasta']],
        'work_restrictions' => ['Restricciones de trabajo', ['restricciones', 'restriccion', 'restricciones laborales', 'restricciones de trabajo']],
        'clinic_name' => ['Clínica', ['clinica', 'centro medico', 'proveedor']],
        'doctor' => ['Médico que evaluó', ['medico', 'medico evaluador', 'medico ocupacional', 'doctor']],
        'cmp' => ['CMP', ['cmp', 'colegiatura']],
        'diagnoses' => ['Códigos CIE-10', ['cie10', 'cie-10', 'cie 10', 'codigo cie10', 'codigos cie-10']],
        'recommendations' => ['Recomendaciones', ['recomendaciones', 'recomendacion']],
        'observations' => ['Observaciones', ['observaciones', 'observacion', 'comentarios']],
    ];

    private const TYPES = ['preocupacional' => 'pre_employment', 'pre ocupacional' => 'pre_employment', 'pre-ocupacional' => 'pre_employment', 'ingreso' => 'pre_employment', 'preempleo' => 'pre_employment',
        'periodico' => 'periodic', 'anual' => 'periodic', 'ocupacional' => 'periodic', 'retiro' => 'exit', 'de retiro' => 'exit', 'egreso' => 'exit', 'post ocupacional' => 'exit', 'postocupacional' => 'exit',
        'reintegro' => 'return_to_work', 'reincorporacion' => 'return_to_work', 'cambio de puesto' => 'position_change', 'otro' => 'other'];

    private const FITNESS = ['apto' => 'fit', 'apto sin restricciones' => 'fit', 'apto con restricciones' => 'fit_with_restrictions', 'apto con restriccion' => 'fit_with_restrictions', 'apto c/restriccion' => 'fit_with_restrictions',
        'no apto' => 'unfit', 'no apto temporal' => 'unfit', 'observado' => 'pending', 'pendiente' => 'pending', 'en proceso' => 'pending', '' => 'pending'];

    public function preview(Request $request): JsonResponse
    {
        $this->canAny(['emo.medical_exams.create']);
        $p = $this->parse($request, $this->reauthId($request));

        return response()->json(['data' => ['headers' => $p['headers'], 'map' => $p['map'],
            'fields' => array_map(fn ($k, $f) => ['key' => $k, 'label' => $f[0], 'required' => in_array($k, ['document', 'exam_on'], true)], array_keys(self::FIELDS), self::FIELDS),
            'can_issue_fitness' => $this->canIssueFitness(), 'rows' => array_map(fn ($r) => $this->public($r), $p['rows'])] + $this->counts($p['rows'])]);
    }

    public function import(Request $request, RecordsService $records): JsonResponse
    {
        $this->canAny(['emo.medical_exams.create']);
        $reauth = $this->reauthId($request);
        $p = $this->parse($request, $reauth);
        if (! array_filter($p['rows'], fn ($r) => $r['action'] !== 'error')) {
            $this->bad('Ninguna fila se puede importar: revisa las columnas y corrige el archivo.');
        }
        $res = Registry::resource('EMO', 'medical_exam_orders');
        $out = [];
        foreach ($p['rows'] as $r) {
            $r['result'] = $r['action'];
            if ($r['action'] === 'import') {
                try {
                    // La orden se crea y se cierra junto con el resultado: si el resultado no entra, no queda una orden suelta.
                    DB::transaction(function () use ($r, $res, $records, $reauth) {
                        $id = $r['order_id'] ?? $records->create($res, array_filter(['worker_id' => $r['worker_id'], 'exam_type' => $r['exam_type'], 'clinic_name' => $r['data']['clinic_name'] ?? null,
                            'scheduled_at' => $r['data']['exam_on'].'T12:00:00-05:00'], fn ($v) => $v !== null))['id'];
                        $this->register($this->order($id), $r['data'], $reauth);
                    });
                    $r['result'] = 'imported';
                } catch (\Throwable $e) {
                    $r['result'] = 'error';
                    $r['errors'] = [$e instanceof ApiProblem ? (string) (collect($e->extra['errors'] ?? [])->flatten()->first() ?? $e->detail ?? $e->title) : 'No se pudo registrar esta fila.'];
                    if (! $e instanceof ApiProblem) {
                        report($e);
                    }
                }
            }
            $out[] = $r;
        }
        $count = fn (string $x) => count(array_filter($out, fn ($r) => $r['result'] === $x));
        $done = ['imported' => $count('imported'), 'already' => $count('already'), 'failed' => $count('error')];
        $id = $this->store($request, $out, $done);

        return response()->json(['data' => ['import_id' => $id, 'total' => count($out), 'rows' => array_map(fn ($r) => $this->public($r), $out)] + $done], 201);
    }

    /** @return array{headers: list<string>, map: array<string, int>, rows: list<array<string, mixed>>} */
    private function parse(Request $request, string $reauth): array
    {
        $v = $request->validate(['file' => ['required', 'file', 'max:5120'], 'map' => ['nullable', 'array'], 'map.*' => ['nullable', 'integer', 'min:0', 'max:16383'],
            'results' => ['nullable', 'array', 'max:30'], 'results.*' => ['integer', 'min:0', 'max:16383'],
            'exam_type' => ['nullable', 'in:pre_employment,periodic,exit,return_to_work,position_change,other'], 'clinic_name' => ['nullable', 'string', 'max:200']],
            ['file.required' => 'Elige el archivo que envió la clínica.', 'file.max' => 'El archivo pesa más de 5 MB.']);
        $file = $request->file('file');
        UploadGuard::spreadsheet($file, 'file', 'Sube el archivo de la clínica en Excel (.xlsx) o CSV.');
        try {
            $sheet = SheetReader::read($file->getRealPath(), $file->getClientOriginalName());
        } catch (\Throwable) {
            $this->bad('No pudimos leer el archivo. Ábrelo en Excel, guárdalo como .xlsx y vuelve a intentarlo.');
        }
        // La fila de títulos es la que más nombres conocidos tiene en las primeras 20 (las clínicas ponen membrete arriba).
        [$headerRow, $auto, $best] = [null, [], 0];
        foreach (array_slice($sheet, 0, 20, true) as $n => $cells) {
            $found = $this->detect($cells);
            if (count($found) > $best) {
                [$headerRow, $auto, $best] = [$n, $found, count($found)];
            }
        }
        if ($headerRow === null) {
            $this->bad('No encontramos la fila de títulos. La primera hoja debe tener una columna con el documento y otra con la fecha del examen.');
        }
        $headers = array_map('strval', $sheet[$headerRow]);
        $map = isset($v['map']) ? array_map('intval', array_intersect_key(array_filter($v['map'], fn ($x) => $x !== null && $x !== ''), self::FIELDS)) : $auto;
        $data = array_filter($sheet, fn ($cells, $n) => $n > $headerRow && implode('', array_map('trim', $cells)) !== '', ARRAY_FILTER_USE_BOTH);
        if (count($data) > self::MAX_ROWS) {
            $this->bad('Carga hasta '.self::MAX_ROWS.' filas por archivo. Divídelo en partes.');
        }
        if (! isset($map['document'], $map['exam_on'])) {
            return ['headers' => $headers, 'map' => $map, 'rows' => []];   // La pantalla pide indicar esas columnas.
        }
        $results = array_diff($v['results'] ?? [], $map);
        $rows = [];
        $seen = [];
        foreach ($data as $n => $cells) {
            $rows[] = $this->row($n, $cells, $map, $headers, $results, $v, $seen);
        }
        $this->markExisting($rows, $reauth);

        return ['headers' => $headers, 'map' => $map, 'rows' => $rows];
    }

    /** @param array<string, int> $seen */
    private function row(int $n, array $cells, array $map, array $headers, array $results, array $v, array &$seen): array
    {
        $get = fn (string $k) => isset($map[$k]) ? trim((string) ($cells[$map[$k]] ?? '')) : '';
        $errors = [];
        $doc = strtoupper((string) preg_replace('/[\s.\-]/', '', $get('document')));
        if (preg_match('/^\d{6,7}$/', $doc)) {
            $doc = str_pad($doc, 8, '0', STR_PAD_LEFT);   // Excel borra los ceros de la izquierda del DNI.
        }
        $worker = null;
        if ($doc === '') {
            $errors[] = 'Falta el documento.';
        } else {
            foreach (['DNI', 'CE', 'PTP', 'PASSPORT', 'OTHER'] as $type) {
                if ($worker = DB::selectOne("select w.id, w.full_name from workers w where w.document_number_hash = decode(?, 'hex') and w.document_type = ? and w.deleted_at is null".\App\Core\Auth\Scope::andTable('workers', 'w').' limit 1', [WorkerRules::documentHash($type, $doc), $type])) {
                    break;
                }
            }
            if (! $worker) {
                $errors[] = 'No hay un trabajador con ese documento.';
            }
        }
        $typeRaw = $get('exam_type');
        $type = $typeRaw === '' ? ($v['exam_type'] ?? null) : (self::TYPES[$this->norm($typeRaw)] ?? self::TYPES[(string) preg_replace('/^(examen|emo|evaluacion)( medic[oa])?( de)? /', '', $this->norm($typeRaw))] ?? null);
        if (! $type) {
            $errors[] = $typeRaw === '' ? 'Falta el tipo de examen: elígelo arriba para todo el archivo.' : "Tipo de examen «{$typeRaw}» no reconocido.";
        }
        $on = $this->date($get('exam_on'));
        if (! $on) {
            $errors[] = $get('exam_on') === '' ? 'Falta la fecha del examen.' : "Fecha «{$get('exam_on')}» no válida: usa dd/mm/aaaa.";
        }
        $fitRaw = $get('fitness');
        $fitness = self::FITNESS[$this->norm($fitRaw)] ?? null;
        if ($fitness === null) {
            $errors[] = "Aptitud «{$fitRaw}» no reconocida: usa Apto, Apto con restricciones, No apto u Observado.";
        }
        $until = $get('valid_until') === '' ? null : $this->date($get('valid_until'));
        if ($get('valid_until') !== '' && ! $until) {
            $errors[] = "Vigencia «{$get('valid_until')}» no válida: usa dd/mm/aaaa.";
        }
        $note = null;
        if ($fitness && $fitness !== 'pending' && ! $this->canIssueFitness()) {
            $fitness = 'pending';
            $note = 'La aptitud queda pendiente: la emite el médico ocupacional.';
        }
        $data = array_filter([
            'exam_on' => $on, 'clinic_name' => $get('clinic_name') ?: ($v['clinic_name'] ?? null), 'examining_doctor_name' => $get('doctor'), 'examining_doctor_cmp' => $get('cmp'),
            'results' => array_values(array_filter(array_map(fn ($i) => ['exam' => mb_substr($headers[$i] ?? '', 0, 80), 'result' => trim((string) ($cells[$i] ?? ''))], $results), fn ($x) => $x['exam'] !== '' && $x['result'] !== '')),
            'diagnoses' => array_map(fn ($c) => ['code' => strtoupper($c)], preg_split('/[\s,;\/]+/', $get('diagnoses'), -1, PREG_SPLIT_NO_EMPTY)),
            'recommendations' => $get('recommendations'), 'observations' => $get('observations'), 'fitness_result' => $fitness,
            'work_restrictions' => $fitness === 'pending' ? null : $get('work_restrictions'), 'fitness_valid_until' => in_array($fitness, ['fit', 'fit_with_restrictions'], true) ? $until : null,
        ], fn ($x) => $x !== null && $x !== '' && $x !== []);
        if (! $errors) {
            $check = Validator::make($data, ...self::rules());
            $errors = array_values(array_unique($check->errors()->all()));
            if (! $errors && $fitness === 'fit_with_restrictions' && empty($data['work_restrictions'])) {
                $errors[] = 'Dice «apto con restricciones», pero no trae cuáles.';
            }
        }
        if (! $errors) {
            $key = "{$worker->id}|{$type}|{$on}";
            if (isset($seen[$key])) {
                $errors[] = "Repite la fila {$seen[$key]}.";
            }
            $seen[$key] ??= $n;
        }
        $order = $errors ? null : DB::selectOne("select id, position_id from medical_exam_orders where worker_id = ? and exam_type = ? and status in ('created', 'scheduled', 'attended') and deleted_at is null
            order by abs(coalesce(scheduled_at, created_at)::date - ?::date) limit 1", [$worker->id, $type, $on]);
        if (! $errors && ($data['fitness_valid_until'] ?? null) && $data['fitness_valid_until'] > ($max = self::validityLimit($order?->position_id, $on)[0])) {
            $errors[] = 'La vigencia pasa del máximo para su puesto: hasta el '.date('d/m/Y', strtotime($max)).'.';
        }

        return ['row' => $n, 'doc' => $doc, 'worker_id' => $worker?->id, 'name' => $worker?->full_name, 'exam_type' => $type, 'exam_on' => $on, 'fitness' => $fitness, 'order_id' => $order?->id,
            'data' => $data, 'note' => $note, 'action' => $errors ? 'error' : 'import', 'errors' => $errors];
    }

    /** Marca lo que ya está en la base médica: el mismo trabajador, tipo y fecha no se registra dos veces. */
    private function markExisting(array &$rows, string $reauth): void
    {
        $ids = array_values(array_unique(array_column(array_filter($rows, fn ($r) => $r['action'] === 'import'), 'worker_id')));
        if (! $ids) {
            return;
        }
        $have = $this->med($reauth, fn ($db) => array_column($db->select("select worker_id || '|' || exam_type || '|' || exam_on as k from medical_exams where worker_id = any(?::uuid[]) and deleted_at is null and status <> 'annulled'",
            ['{'.implode(',', $ids).'}']), 'k'));
        foreach ($rows as &$r) {
            if ($r['action'] === 'import' && in_array("{$r['worker_id']}|{$r['exam_type']}|{$r['exam_on']}", $have, true)) {
                $r['action'] = 'already';
            }
        }
    }

    private function store(Request $request, array $out, array $done): string
    {
        $file = $request->file('file');
        $me = (string) auth()->id();
        $company = app(\App\Core\Tenancy\CompanyContext::class)->companyId;
        $id = DB::selectOne(
            "insert into bulk_imports (company_id, import_type, template_version, mode, status, total_rows, ok_rows, error_rows, skipped_rows, options, started_by, started_at, finished_at, created_by, updated_by)
             values (?, 'medical_exams', ?, 'create', ?, ?, ?, ?, ?, ?::jsonb, ?, now(), now(), ?, ?) returning id",
            [$company, self::VERSION, $done['failed'] === 0 ? 'completed' : ($done['imported'] + $done['already'] > 0 ? 'completed_with_errors' : 'failed'), count($out), $done['imported'], $done['failed'], $done['already'],
                json_encode($done + ['file_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'sha256' => hash_file('sha256', $file->getRealPath())], JSON_UNESCAPED_UNICODE), $me, $me, $me])->id;
        foreach ($out as $r) {
            // Sin aptitud ni ningún dato de salud: solo quién, qué examen y si entró.
            DB::insert('insert into bulk_import_rows (company_id, bulk_import_id, row_number, payload, status, errors, worker_id, created_by, updated_by) values (?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?, ?)',
                [$company, $id, $r['row'], json_encode(['document' => '****'.substr($r['doc'], -4), 'name' => $r['name'], 'exam_type' => $r['exam_type'], 'exam_on' => $r['exam_on'], 'result' => $r['result']], JSON_UNESCAPED_UNICODE),
                    ['imported' => 'ok', 'already' => 'skipped'][$r['result']] ?? 'error', $r['errors'] ? json_encode(['Fila no importada: revísala en el archivo de la clínica.'], JSON_UNESCAPED_UNICODE) : null, $r['worker_id'], $me, $me]);
        }

        return $id;
    }

    private function counts(array $rows): array
    {
        $by = fn (string $a) => count(array_filter($rows, fn ($r) => $r['action'] === $a));

        return ['total' => count($rows), 'valid' => $by('import'), 'already' => $by('already'), 'with_errors' => $by('error')];
    }

    private function public(array $r): array
    {
        return ['document' => $r['doc'] === '' ? '' : '****'.substr($r['doc'], -4), 'new_order' => $r['action'] === 'import' && $r['order_id'] === null]
            + array_intersect_key($r, array_flip(['row', 'name', 'exam_type', 'exam_on', 'fitness', 'note', 'action', 'errors', 'result']));
    }

    /** @return array<string, int> */
    private function detect(array $cells): array
    {
        $norm = array_map(fn ($c) => $this->norm((string) $c), $cells);
        $map = [];
        foreach (self::FIELDS as $key => [, $names]) {
            foreach ($names as $name) {
                $i = array_search($name, $norm, true);
                if ($i !== false && ! in_array($i, $map, true)) {
                    $map[$key] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    private function date(string $v): ?string
    {
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {   // fecha de Excel (días desde 1899-12-30)
            return gmdate('Y-m-d', (int) round((floor((float) $v) - 25569) * 86400));
        }
        $v = explode(' ', $v)[0];
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y', 'd.m.Y', 'j/n/Y'] as $f) {
            $d = \DateTime::createFromFormat('!'.$f, $v);
            if ($d && $d->format($f) === $v) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    private function norm(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);

        return trim((string) preg_replace('/\s+/', ' ', rtrim($s, '.:*')));
    }

    private function bad(string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', $msg, ['errors' => ['file' => [$msg]]]);
    }
}
