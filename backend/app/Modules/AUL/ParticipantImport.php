<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\WorkerRules;
use App\Modules\TRB\SheetReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Matricular importando un Excel (M-AUL SCR-AUL-05; mismo recorrido que la importación de preguntas):
 *  GET  /aul/admin/courses/{id}/participants/import/template   plantilla oficial .xlsx versionada
 *  POST /aul/admin/courses/{id}/participants/import/preview    {file} revisa fila por fila sin guardar nada
 *  POST /aul/admin/courses/{id}/participants/import            {file} matricula solo las filas válidas
 * Columnas: tipo y número de documento del trabajador y fecha límite (opcional). El trabajador debe existir y estar activo;
 * quien ya está matriculado no se duplica. El capacitador solo importa con el permiso «matricular» (RN-AUL-02).
 */
class ParticipantImport extends Controller
{
    public const VERSION = 'AUL-P1';

    private const MAX_ROWS = 1000;

    private const COLUMNS = ['doc_type' => 'Tipo de documento', 'doc' => 'Número de documento', 'due_on' => 'Fecha límite'];

    private const DOC_TYPES = ['dni' => 'DNI', 'ce' => 'CE', 'carne de extranjeria' => 'CE', 'ptp' => 'PTP', 'pasaporte' => 'PASSPORT', 'passport' => 'PASSPORT', 'otro' => 'OTHER', 'other' => 'OTHER'];

    public function __construct(private RecordsService $records) {}

    public function template(string $id): Response
    {
        $c = $this->course($id);
        $rows = [
            ['EscudoSST · Plantilla de matrícula del aula · versión '.self::VERSION],
            ['Una fila por trabajador desde la fila 6. Obligatorio: número de documento. Tipo: DNI, CE, PTP, Pasaporte u Otro (vacío = DNI). Fecha límite opcional (dd/mm/aaaa).'],
            ['El trabajador debe estar registrado y activo en Trabajadores. Quien ya está matriculado en el curso no se duplica.'],
            ['Curso: '.$c->code.' · '.$c->title],
            array_values(self::COLUMNS),
            ['DNI', '12345678', ''],
        ];

        return response(Xlsx::build('Participantes', $rows, 5), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="plantilla-matricula-'.self::VERSION.'.xlsx"',
        ]);
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $c = $this->course($id);
        $rows = $this->parse($request, $c);

        return response()->json(['data' => $this->counts($rows) + ['version' => self::VERSION, 'rows' => array_map(fn ($r) => $this->public($r), $rows)]]);
    }

    public function import(Request $request, string $id): JsonResponse
    {
        $c = $this->course($id);
        if ($c->status !== 'published') {
            throw new ApiProblem(409, 'conflict', 'Curso en borrador', 'Publica el curso antes de matricular.');
        }
        $rows = $this->parse($request, $c);
        $res = Registry::resource('AUL', 'course_enrollments');
        $me = (string) auth()->id();
        $created = [];
        $out = [];
        foreach ($rows as $r) {
            $r['result'] = $r['action'];
            if ($r['action'] === 'enroll') {
                try {
                    $row = DB::transaction(fn () => $this->records->create($res, array_filter(['course_id' => $c->id, 'worker_id' => $r['worker_id'], 'source' => 'manual', 'enrolled_by' => $me,
                        'due_on' => $r['due_on'], 'status' => 'enrolled'], fn ($v) => $v !== null)));
                    $created[] = $row['id'];
                    $r['result'] = 'enrolled';
                } catch (\Throwable $e) {
                    $r['result'] = 'error';
                    $r['errors'] = [$e instanceof ApiProblem ? (string) ($e->detail ?? $e->getMessage()) : 'No se pudo matricular: revisa los datos de la fila.'];
                    if (! $e instanceof ApiProblem) {
                        report($e);
                    }
                }
            }
            $out[] = $this->public($r) + ['result' => $r['result']];
        }
        try {
            if ($created) {
                AulAlerts::enrolled($created);   // M-AUL §10 «Matrícula en un curso» (nunca interrumpe la importación)
            }
        } catch (\Throwable $e) {
            report($e);
        }
        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
             values (?, ?, ?, 'user', 'course_enrollments.import', 'AUL', 'courses', ?, ?::jsonb)",
            [$ctx->companyId, $me, $ctx->roleCode, $c->id, json_encode(['version' => self::VERSION, 'total' => count($rows), 'enrolled' => count($created)])]);

        return response()->json(['data' => ['total' => count($rows), 'enrolled' => count($created), 'already' => count(array_filter($out, fn ($r) => $r['result'] === 'already')),
            'failed' => count(array_filter($out, fn ($r) => $r['result'] === 'error')), 'rows' => $out]]);
    }

    private function parse(Request $request, object $c): array
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']], ['file.required' => 'Elige el archivo de Excel.', 'file.max' => 'El archivo pesa más de 5 MB.']);
        $file = $request->file('file');
        \App\Core\Support\UploadGuard::spreadsheet($file, 'file', 'Sube la plantilla en Excel (.xlsx) o CSV.');
        try {
            $sheet = SheetReader::read($file->getRealPath(), $file->getClientOriginalName());
        } catch (\Throwable) {
            $this->fail('No pudimos leer el archivo. Descarga la plantilla y vuelve a intentarlo.');
        }
        $first = $sheet[array_key_first($sheet) ?? 0][0] ?? '';
        if (! str_contains((string) $first, self::VERSION)) {
            $this->fail('La plantilla no es la vigente (versión '.self::VERSION.'). Descarga la plantilla nueva y copia a los participantes en ella.');
        }
        $map = null;
        $headerRow = 0;
        foreach ($sheet as $n => $cells) {
            $norm = array_map(fn ($x) => $this->norm((string) $x), $cells);
            if (in_array($this->norm(self::COLUMNS['doc']), $norm, true)) {
                $map = [];
                foreach (self::COLUMNS as $key => $title) {
                    $i = array_search($this->norm($title), $norm, true);
                    if ($i !== false) {
                        $map[$key] = $i;
                    }
                }
                $headerRow = $n;
                break;
            }
        }
        if ($map === null) {
            $this->fail('No encontramos la fila de títulos de la plantilla (Tipo de documento, Número de documento, Fecha límite).');
        }
        $data = array_filter($sheet, fn ($n) => $n > $headerRow, ARRAY_FILTER_USE_KEY);
        $data = array_filter($data, fn ($cells) => implode('', array_map(fn ($x) => trim((string) $x), $cells)) !== '');
        // La fila de ejemplo de la plantilla no se importa si quedó tal cual.
        $data = array_filter($data, fn ($cells) => trim((string) ($cells[$map['doc']] ?? '')) !== '12345678');
        if ($data === []) {
            $this->fail('La plantilla no tiene participantes: completa una fila por trabajador.');
        }
        if (count($data) > self::MAX_ROWS) {
            $this->fail('Carga hasta '.self::MAX_ROWS.' participantes por archivo.');
        }
        $enrolled = array_flip(array_column(DB::select("select worker_id from course_enrollments where course_id = ? and deleted_at is null and status <> 'cancelled' and worker_id is not null", [$c->id]), 'worker_id'));
        $seen = [];
        $rows = [];
        foreach ($data as $n => $cells) {
            $get = fn (string $k) => isset($map[$k]) ? trim((string) ($cells[$map[$k]] ?? '')) : '';
            $errors = [];
            $typeRaw = $get('doc_type');
            $type = $typeRaw === '' ? 'DNI' : (self::DOC_TYPES[$this->norm($typeRaw)] ?? null);
            if (! $type) {
                $errors[] = "Tipo de documento «{$typeRaw}» no válido: usa DNI, CE, PTP, Pasaporte u Otro.";
            }
            $doc = strtoupper(preg_replace('/[\s.\-]/', '', $get('doc')));
            $worker = null;
            if ($doc === '') {
                $errors[] = 'Falta el número de documento.';
            } elseif ($type) {
                $worker = DB::selectOne("select id, full_name, status from workers where document_number_hash = decode(?, 'hex') and document_type = ? and deleted_at is null order by (status = 'active') desc limit 1",
                    [WorkerRules::documentHash($type, $doc), $type]);
                if (! $worker) {
                    $errors[] = "No hay un trabajador con {$type} {$doc}.";
                } elseif ($worker->status !== 'active') {
                    $errors[] = 'El trabajador no está activo.';
                }
            }
            $due = null;
            $dueRaw = $get('due_on');
            if ($dueRaw !== '') {
                $due = $this->date($dueRaw);
                if ($due === null) {
                    $errors[] = "Fecha límite «{$dueRaw}» no válida: usa dd/mm/aaaa.";
                } elseif ($due < now('America/Lima')->toDateString()) {
                    $errors[] = 'La fecha límite no puede ser pasada.';
                }
            }
            $action = $errors ? 'error' : 'enroll';
            if (! $errors && $worker) {
                if (isset($seen[$worker->id])) {
                    $errors[] = "El trabajador ya está en la fila {$seen[$worker->id]}.";
                    $action = 'error';
                } elseif (isset($enrolled[$worker->id])) {
                    $action = 'already';
                }
                $seen[$worker->id] = $n;
            }
            $rows[] = ['row' => $n, 'doc_type' => $type ?? $typeRaw, 'doc' => $doc, 'worker_id' => $worker?->id, 'name' => $worker?->full_name, 'due_on' => $due, 'action' => $action, 'errors' => $errors];
        }

        return $rows;
    }

    private function counts(array $rows): array
    {
        $by = fn (string $a) => count(array_filter($rows, fn ($r) => $r['action'] === $a));

        return ['total' => count($rows), 'valid' => $by('enroll'), 'already' => $by('already'), 'with_errors' => $by('error')];
    }

    /** Lo que vuelve al navegador: el documento enmascarado (solo los 4 últimos dígitos). */
    private function public(array $r): array
    {
        return ['row' => $r['row'], 'document' => $r['doc'] === '' ? '' : $r['doc_type'].' ****'.substr($r['doc'], -4), 'name' => $r['name'], 'due_on' => $r['due_on'],
            'action' => $r['action'], 'errors' => $r['errors']];
    }

    private function date(string $v): ?string
    {
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {   // fecha de Excel (días desde 1899-12-30)
            return date('Y-m-d', (int) round(((float) $v - 25569) * 86400));
        }
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $f) {
            $d = \DateTime::createFromFormat('!'.$f, $v);
            if ($d && $d->format($f) === $v) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    private function course(string $id): object
    {
        if (in_array(app(CompanyContext::class)->roleCode, ['worker', 'external_learner'], true)) {
            throw ApiProblem::forbidden('Tus cursos están en «Mis cursos».');
        }
        $trainer = TrainerAccess::isTrainer();
        $c = Str::isUuid($id) ? DB::selectOne('select c.id, c.code, c.title, c.status from courses c where c.id = ? and c.deleted_at is null and c.company_id is not null'
            .($trainer ? ' and exists (select 1 from trainer_permissions tp where tp.course_id = c.id and tp.trainer_user_id = ? and tp.deleted_at is null)' : ''),
            $trainer ? [$id, (string) auth()->id()] : [$id]) : null;
        if (! $c) {
            throw ApiProblem::notFound('El curso no existe, es de otra empresa o no lo tienes asignado.');
        }
        TrainerAccess::require($c->id, 'can_enroll', 'No tienes permiso para matricular en este curso.');

        return $c;
    }

    private function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));

        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
    }

    private function fail(string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', $msg, ['errors' => ['file' => [$msg]]]);
    }
}
