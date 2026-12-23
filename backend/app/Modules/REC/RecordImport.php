<?php

namespace App\Modules\REC;

use App\Core\Http\ApiProblem;
use App\Core\Support\UploadGuard;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\DOC\FilesController;
use App\Modules\TRB\SheetReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Importar desde Excel, igual para todas las listas que lo permiten:
 *
 *  GET  /records/{module}/{table}/import/template  plantilla con listas desplegables y la hoja «Cómo llenar»
 *  POST /records/{module}/{table}/import/preview   {file} revisa cada fila sin guardar: nueva, ya existe, sin cambios o con error
 *  POST /records/{module}/{table}/import           {file, existing: update|skip} guarda; una fila con error no frena a las demás
 *
 * Dentro de la ficha de un padre (p. ej. el contenido de un botiquín) se envía fixed[campo]=id y esa columna no sale.
 * Cada fila pasa por el motor común (RecordsService): mismos permisos, reglas, alcance, límites del plan y bitácora.
 * Los registros con valor legal (eventos, firmas, aprobaciones, entregas…) no se cargan por aquí: siguen su flujo.
 */
class RecordImport extends Controller
{
    private const MAX_ROWS = 500;

    /**
     * Tabla → keys: con qué se reconoce que una fila ya existe (se usa la primera clave que venga completa);
     * skip: columnas que no van en la plantilla porque las pone el sistema o el flujo del registro.
     */
    private const TABLES = [
        'sites' => ['keys' => [['code'], ['name']]],
        'areas' => ['keys' => [['site_id', 'code'], ['site_id', 'name']]],
        'positions' => ['keys' => [['code'], ['name']], 'skip' => ['emo_protocol_code', 'emo_periodicity_param']],
        'work_shifts' => ['keys' => [['code'], ['name']]],
        'sst_objectives' => ['keys' => [['year', 'code'], ['year', 'title']], 'skip' => ['indicator_kpi_id']],
        'legal_requirements' => ['keys' => [['legal_norm_id', 'article', 'requirement'], ['legal_norm_id', 'requirement']]],
        'hazard_catalog' => ['keys' => [['code'], ['hazard', 'risk']]],
        'iperc_rows' => ['keys' => [['iperc_version_id', 'activity', 'task', 'hazard'], ['iperc_version_id', 'activity', 'task', 'hazard_catalog_id']]],
        'ppe_items' => ['keys' => [['code'], ['name']]],
        'ppe_position_requirements' => ['keys' => [['position_id', 'ppe_item_id']]],
        'emergency_equipment' => ['keys' => [['code'], ['serial_number']]],
        'first_aid_kits' => ['keys' => [['code']]],
        'first_aid_kit_items' => ['keys' => [['kit_id', 'item_name']]],
        'monitoring_points' => ['keys' => [['code'], ['site_id', 'name']]],
        'report_points' => ['keys' => [['code'], ['site_id', 'name']], 'skip' => ['token_last4', 'report_count', 'last_used_at', 'revoked_at']],
        'access_points' => ['keys' => [['code'], ['site_id', 'name']]],
        'contractors' => ['keys' => [['ruc']]],
        'contractor_requirements' => ['keys' => [['requirement_code'], ['name']]],
        'trainings' => ['keys' => [['code'], ['title']], 'skip' => ['status', 'course_id', 'materials_document_id', 'certificate_template_id', 'training_program_item_id']],
        'training_program_items' => ['keys' => [['training_program_id', 'topic', 'planned_month'], ['training_program_id', 'topic']], 'skip' => ['status', 'reschedule_reason', 'training_id']],
        'program_activities' => ['keys' => [['program_id', 'code'], ['program_id', 'title']], 'skip' => ['status', 'cancel_reason', 'auto_execution_rule', 'annual_plan_item_id', 'linked_module']],
        'man_hours' => ['keys' => [['period_year', 'period_month', 'site_id'], ['period_year', 'period_month']], 'skip' => ['source']],
        'brigades' => ['keys' => [['site_id', 'name']]],
        'environmental_aspects' => ['keys' => [['site_id', 'activity', 'aspect', 'impact'], ['activity', 'aspect', 'impact']]],
        'waste_records' => ['keys' => [['manifest_number'], ['site_id', 'waste_type', 'generated_on', 'description']]],
        'budget_lines' => ['keys' => [['budget_id', 'category', 'description']]],
        'inspection_template_items' => ['keys' => [['template_id', 'item_code']]],
        'procedures' => ['keys' => [['code'], ['title']], 'skip' => ['status']],
    ];

    /** Opciones de cada referencia ya leídas en esta petición. */
    private array $options = [];

    public function __construct(private RecordsService $records, private RecordsController $gate) {}

    public static function allows(string $table): bool
    {
        return isset(self::TABLES[$table]);
    }

    public function template(Request $request, string $module, string $table): Response
    {
        $res = $this->importable($request, $module, $table);
        $fields = $this->fields($res, $this->fixed($request, $res));
        $auto = AutoCode::field($res);
        $lists = [];
        $guide = [['Columna', '¿Obligatorio?', 'Qué se pone']];
        foreach ($fields as $i => $f) {
            if ($f['type'] === 'enum') {
                $lists[$i] = ['title' => $f['label'], 'values' => array_column($f['options'], 'label'), 'strict' => true];
            } elseif ($f['type'] === 'bool') {
                $lists[$i] = ['title' => $f['label'], 'values' => ['Sí', 'No'], 'strict' => true];
            } elseif ($f['type'] === 'ref') {
                $lists[$i] = ['title' => $f['label'], 'values' => array_column($this->refOptions($res, $f), 'label'), 'strict' => false];
            }
            $guide[] = [$f['label'], ! empty($f['required']) && $f['name'] !== $auto ? 'Sí' : 'No',
                trim(($f['name'] === $auto ? 'Si lo dejas vacío, el sistema genera el código. ' : '').(FieldHelp::for($table, $f['name']) ?? '').' '.$this->format($f))];
        }
        $title = Registry::data()['resources'][$table]['tab'];
        $keys = implode(' o por ', array_map(fn ($k) => implode(' + ', array_map(fn ($c) => '«'.Registry::field($res, $c)['label'].'»', array_values(array_filter($k, fn ($c) => in_array($c, array_column($fields, 'name'), true))))), array_values(array_filter(self::TABLES[$table]['keys'], fn ($k) => array_intersect($k, array_column($fields, 'name')) !== []))));
        $guide[] = ['', '', ''];
        $guide[] = ['Volver a importar', '', "Una fila se reconoce como ya registrada por {$keys}. Antes de guardar se te pregunta si la actualizas o la dejas como está. Las celdas vacías no borran lo que ya estaba."];

        return response(Xlsx::build($title, [
            ["EscudoSST · Plantilla para importar · {$title}"],
            ['Una fila por registro desde la fila 4. Las columnas con * son obligatorias. La hoja «Cómo llenar» explica cada columna.'],
            array_map(fn ($f) => $f['label'].(! empty($f['required']) && $f['name'] !== $auto ? ' *' : ''), $fields),
        ], 3, $lists, $guide), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="plantilla-'.Str::slug($title).'.xlsx"',
        ]);
    }

    public function preview(Request $request, string $module, string $table): JsonResponse
    {
        $res = $this->importable($request, $module, $table);
        $rows = $this->review($request, $res);

        return response()->json(['data' => $this->counts($rows) + [
            'can_update' => $this->records->abilities($res)['update'],
            'rows' => array_map($this->public(...), $rows),
        ]]);
    }

    public function import(Request $request, string $module, string $table): JsonResponse
    {
        $res = $this->importable($request, $module, $table);
        $request->validate(['existing' => ['nullable', 'in:update,skip']]);
        $update = $request->input('existing') === 'update';
        if ($update && ! $this->records->abilities($res)['update']) {
            throw ApiProblem::forbidden('Tu rol puede crear registros, pero no actualizar los que ya existen. Elige «Dejarlos como están».');
        }
        if (! app()->runningInConsole()) {
            @set_time_limit(300);
        }
        $rows = $this->review($request, $res);

        // Una fila puede depender de otra del mismo archivo (p. ej. el área superior): se guarda cuando esa ya existe.
        $pending = array_keys($rows);
        do {
            $before = count($pending);
            $again = [];
            foreach ($pending as $k) {
                if ($rows[$k]['waits'] !== []) {
                    $this->options = [];
                    $rows[$k] = $this->resolveWaiting($res, $rows[$k]);
                    if ($rows[$k]['waits'] !== []) {
                        $again[] = $k;

                        continue;
                    }
                }
                $rows[$k] = $this->save($res, $rows[$k], $update);
            }
            $pending = $again;
        } while ($pending !== [] && count($pending) < $before);
        foreach ($pending as $k) {
            $rows[$k]['errors'] = array_map(fn ($w) => "«{$w['label']}»: la fila de «{$w['text']}» no se pudo guardar.", array_values($rows[$k]['waits']));
            $rows[$k]['action'] = 'error';
            $rows[$k]['result'] = 'error';
        }
        $n = array_count_values(array_column($rows, 'result')) + ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'error' => 0];
        $import = $this->log($request->file('file'), $module, $table, $rows, $n, $update);

        return response()->json(['data' => [
            'import_id' => $import, 'total' => count($rows), 'created' => $n['created'], 'updated' => $n['updated'],
            'unchanged' => $n['unchanged'], 'skipped' => $n['skipped'], 'failed' => $n['error'],
            'rows' => array_map($this->public(...), $rows),
        ]]);
    }

    // ── Revisión ─────────────────────────────────────────────────────────────

    private function importable(Request $request, string $module, string $table): array
    {
        $res = $this->gate->resource($request, $module, $table, 'create');
        if (! self::allows($table)) {
            throw ApiProblem::notFound('Esta lista no se importa desde Excel.');
        }

        return $res;
    }

    /** Valores del padre cuando se importa dentro de su ficha. */
    private function fixed(Request $request, array $res): array
    {
        $out = [];
        foreach ((array) $request->input('fixed', []) as $k => $v) {
            $f = is_string($k) ? Registry::field($res, $k) : null;
            if ($f && $f['type'] === 'ref' && empty($f['readonly']) && is_string($v) && Str::isUuid($v)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** Columnas de la plantilla: los campos que se llenan en el formulario, sin archivos ni datos que pone el sistema. */
    private function fields(array $res, array $fixed): array
    {
        $skip = array_merge(self::TABLES[$res['table']]['skip'] ?? [], array_keys($fixed));

        return array_values(array_filter($res['fields'], fn ($f) => empty($f['readonly']) && empty($f['encrypted'])
            && ! in_array($f['type'], ['file', 'json', 'source'], true) && ! in_array($f['name'], $skip, true)));
    }

    /** @return list<array<string, mixed>> filas revisadas */
    private function review(Request $request, array $res): array
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']],
            ['file.required' => 'Elige el archivo de Excel.', 'file.max' => 'El archivo pesa más de 5 MB.']);
        $file = $request->file('file');
        UploadGuard::spreadsheet($file, 'file', 'Sube la plantilla en Excel (.xlsx) o CSV.');
        try {
            $sheet = SheetReader::read($file->getRealPath(), $file->getClientOriginalName());
        } catch (\Throwable) {
            $this->fail('No pudimos leer el archivo. Descarga la plantilla y vuelve a intentarlo.');
        }
        $fixed = $this->fixed($request, $res);
        $fields = $this->fields($res, $fixed);
        [$header, $map] = $this->header($sheet, $fields, $res);
        $data = array_filter($sheet, fn ($cells, $n) => $n > $header && trim(implode('', $cells)) !== '', ARRAY_FILTER_USE_BOTH);
        if ($data === []) {
            $this->fail('El archivo no tiene filas para importar: completa al menos una debajo de los títulos.');
        }
        if (count($data) > self::MAX_ROWS) {
            $this->fail('Importa hasta '.self::MAX_ROWS.' filas por archivo. Este tiene '.count($data).': divídelo en partes.');
        }

        $rows = [];
        foreach ($data as $n => $cells) {
            $rows[] = $this->read($res, $fields, $map, $n, $cells, $fixed);
        }
        $rows = $this->linkInFile($res, $rows);
        $seen = [];
        foreach ($rows as &$r) {
            $r = $this->classify($res, $r, $seen);
        }

        return $rows;
    }

    /** Fila de títulos: la que tiene más columnas conocidas (sirve la plantilla y también lo exportado desde la lista). */
    private function header(array $sheet, array $fields, array $res): array
    {
        $best = [0, []];
        foreach (array_slice($sheet, 0, 15, true) as $n => $cells) {
            $norm = array_map(fn ($c) => self::norm(rtrim((string) $c, " *\t")), $cells);
            $map = [];
            foreach ($fields as $f) {
                $i = array_search(self::norm($f['label']), $norm, true);
                if ($i !== false) {
                    $map[$f['name']] = $i;
                }
            }
            if (count($map) > count($best[1])) {
                $best = [$n, $map];
            }
        }
        $auto = AutoCode::field($res);
        $missing = array_filter($fields, fn ($f) => ! empty($f['required']) && $f['name'] !== $auto && ! isset($best[1][$f['name']]));
        if ($best[1] === [] || $missing !== []) {
            $this->fail($best[1] === [] ? 'No encontramos los títulos de la plantilla. Descárgala de nuevo y copia tus datos en ella.'
                : 'Al archivo le falta la columna '.implode(', ', array_map(fn ($f) => "«{$f['label']}»", $missing)).'. Descarga la plantilla de nuevo.');
        }

        return $best;
    }

    private function read(array $res, array $fields, array $map, int $n, array $cells, array $fixed): array
    {
        $r = ['row' => $n, 'cells' => [], 'values' => $fixed, 'errors' => [], 'waits' => [], 'existing_id' => null, 'changes' => [], 'action' => 'create'];
        foreach ($fields as $f) {
            $text = isset($map[$f['name']]) ? trim((string) ($cells[$map[$f['name']]] ?? '')) : '';
            if ($text === '' || $text === '—') {
                continue;
            }
            $r['cells'][$f['label']] = $text;
            if ($f['type'] === 'ref' || $f['type'] === 'refs') {
                continue;   // necesita los demás datos de la fila (p. ej. la sede para encontrar el área)
            }
            [$v, $err] = $this->convert($f, $text);
            $err ? $r['errors'][] = $err : $r['values'][$f['name']] = $v;
        }
        // Primero la sede: así «General» se busca entre las áreas de esa sede.
        usort($fields, fn ($a, $b) => ($b['name'] === 'site_id') <=> ($a['name'] === 'site_id'));
        foreach ($fields as $f) {
            $text = $r['cells'][$f['label']] ?? '';
            if ($text === '' || ! in_array($f['type'], ['ref', 'refs'], true)) {
                continue;
            }
            if ($f['type'] === 'refs') {
                $ids = [];
                foreach (array_filter(array_map('trim', preg_split('/[;\n]/', $text))) as $one) {
                    [$id, $err] = $this->resolve($res, $f, $one, $r['values']);
                    $err ? $r['errors'][] = $err : $ids[] = $id;
                }
                $r['values'][$f['name']] = $ids;

                continue;
            }
            [$id, $err] = $this->resolve($res, $f, $text, $r['values']);
            if ($id) {
                $r['values'][$f['name']] = $id;
            } elseif ($f['ref'] === $res['table']) {
                $r['waits'][$f['name']] = ['label' => $f['label'], 'text' => $text, 'error' => $err];
            } else {
                $r['errors'][] = $err;
            }
        }
        $auto = AutoCode::field($res);
        foreach ($fields as $f) {
            if (! empty($f['required']) && $f['name'] !== $auto && ($r['cells'][$f['label']] ?? '') === '') {
                $r['errors'][] = "Falta «{$f['label']}».";
            }
        }

        return $r;
    }

    /** Una referencia a la misma tabla (área superior) puede estar en otra fila del archivo: si no está en ninguna, es un error. */
    private function linkInFile(array $res, array $rows): array
    {
        $names = [];
        foreach ($rows as $k => $r) {
            foreach (['code', 'name', 'title'] as $c) {
                if (is_string($r['values'][$c] ?? null)) {
                    $names[self::norm($r['values'][$c])][] = $k;
                }
            }
        }
        foreach ($rows as $k => $r) {
            foreach ($r['waits'] as $name => $w) {
                $others = array_filter($names[self::norm($w['text'])] ?? [], fn ($x) => $x !== $k && $rows[$x]['errors'] === []);
                if ($others === []) {
                    $rows[$k]['errors'][] = $w['error'];
                    unset($rows[$k]['waits'][$name]);
                }
            }
        }

        return $rows;
    }

    /** ¿Es nueva, ya existe (y qué cambia) o tiene un error? Corre las mismas reglas que al guardar. */
    private function classify(array $res, array $r, array &$seen): array
    {
        if ($r['errors'] === []) {
            $key = $this->key($res, $r['values']);
            if ($key !== null) {
                $mark = json_encode(array_map(fn ($c) => is_string($r['values'][$c]) ? self::norm($r['values'][$c]) : $r['values'][$c], array_combine($key, $key)));
                if (isset($seen[$mark])) {
                    $r['errors'][] = "Está repetida en el archivo: es igual a la fila {$seen[$mark]}.";
                } else {
                    $seen[$mark] = $r['row'];
                    $r['existing_id'] = $this->existing($res, $key, $r['values']);
                }
            }
        }
        if ($r['errors'] === [] && $r['existing_id']) {
            $r['changes'] = $this->changes($res, $r);
            $r['action'] = $r['changes'] === [] && $r['waits'] === [] ? 'unchanged' : 'update';
        }
        if ($r['errors'] === [] && $r['action'] !== 'unchanged') {
            try {
                $this->records->check($res, $r['existing_id'], $this->payload($r));
            } catch (ApiProblem $e) {
                $r['errors'] = $this->messages($e);
            }
        }
        if ($r['errors'] !== []) {
            $r['action'] = 'error';
        }

        return $r;
    }

    /** Primera clave de la tabla con todos sus datos en la fila. */
    private function key(array $res, array $values): ?array
    {
        foreach (self::TABLES[$res['table']]['keys'] as $key) {
            if (! array_filter($key, fn ($c) => ($values[$c] ?? null) === null || $values[$c] === '')) {
                return $key;
            }
        }

        return null;
    }

    private function existing(array $res, array $key, array $values): ?string
    {
        $where = [];
        $bind = [];
        foreach ($key as $c) {
            $text = in_array(Registry::field($res, $c)['type'], ['text', 'longtext'], true);
            $where[] = $text ? "lower(btrim(\"{$c}\")) = lower(btrim(?))" : "\"{$c}\" = ?";
            $bind[] = $values[$c];
        }
        // Horas-hombre sin sede: el registro de toda la empresa, no el de una sede cualquiera.
        foreach (self::TABLES[$res['table']]['keys'][0] as $c) {
            if (! in_array($c, $key, true) && Registry::field($res, $c)['type'] === 'ref' && count(array_diff($key, self::TABLES[$res['table']]['keys'][0])) === 0) {
                $where[] = "\"{$c}\" is null";
            }
        }
        if ($res['soft_delete']) {
            $where[] = 'deleted_at is null';
        }
        if ($res['hybrid']) {
            $where[] = 'company_id is not null';
        }

        return DB::selectOne("select id from \"{$res['table']}\" where ".implode(' and ', $where).' order by id limit 1', $bind)?->id;
    }

    /** Qué cambiaría en el registro que ya existe: [{field, from, to}]. Las celdas vacías no cambian nada. */
    private function changes(array $res, array $r): array
    {
        $current = $this->records->find($res, $r['existing_id']);
        $key = $this->key($res, $r['values']) ?? [];
        $out = [];
        foreach ($r['values'] as $c => $v) {
            $f = Registry::field($res, $c);
            $old = $current[$c] ?? null;
            $same = match ($f['type']) {
                'int', 'number' => $old !== null && abs((float) $old - (float) $v) < 0.0000001,
                'bool' => (bool) $old === (bool) $v,
                'date' => substr((string) $old, 0, 10) === $v,
                'time' => substr((string) $old, 0, 5) === substr((string) $v, 0, 5),
                'datetime' => $old !== null && strtotime((string) $old) === strtotime((string) $v),
                'tags', 'refs' => array_map('strval', (array) $old) === array_map('strval', (array) $v),
                // Lo que sirvió para reconocer la fila no se cambia solo por mayúsculas o tildes.
                default => in_array($c, $key, true) ? self::norm((string) $old) === self::norm((string) $v) : trim((string) $old) === trim((string) $v),
            };
            if (! $same) {
                $out[$c] = ['field' => $f['label'], 'from' => $this->show($f, $old, $current[$c.'__label'] ?? null), 'to' => $r['cells'][$f['label']] ?? ''];
            }
        }

        return $out;
    }

    private function show(array $f, mixed $v, ?string $label): string
    {
        if ($v === null || $v === '' || $v === []) {
            return '—';
        }

        return match ($f['type']) {
            'enum' => array_column($f['options'], 'label', 'value')[$v] ?? (string) $v,
            'bool' => $v ? 'Sí' : 'No',
            'ref' => $label ?? '—',
            'refs' => count((array) $v).' elegido(s)',
            'tags' => implode(', ', (array) $v),
            'date' => date('d/m/Y', strtotime((string) $v)),
            default => Str::limit((string) $v, 120),
        };
    }

    /** Al actualizar solo se envía lo que cambia. */
    private function payload(array $r): array
    {
        return $r['existing_id'] ? array_intersect_key($r['values'], $r['changes']) : $r['values'];
    }

    // ── Guardar ──────────────────────────────────────────────────────────────

    private function resolveWaiting(array $res, array $r): array
    {
        foreach ($r['waits'] as $name => $w) {
            [$id] = $this->resolve($res, Registry::field($res, $name), $w['text'], $r['values']);
            if ($id) {
                $r['values'][$name] = $id;
                unset($r['waits'][$name]);
            }
        }
        if ($r['waits'] === [] && $r['existing_id']) {
            $r['changes'] = $this->changes($res, $r);
            $r['action'] = $r['changes'] === [] ? 'unchanged' : 'update';
        }

        return $r;
    }

    private function save(array $res, array $r, bool $update): array
    {
        if ($r['action'] === 'error' || $r['action'] === 'unchanged' || ($r['action'] === 'update' && ! $update)) {
            $r['result'] = ['error' => 'error', 'unchanged' => 'unchanged', 'update' => 'skipped'][$r['action']];

            return $r;
        }
        try {
            $saved = DB::transaction(fn () => $r['existing_id']
                ? $this->records->update($res, $r['existing_id'], $this->payload($r))
                : $this->records->create($res, $r['values']));
            $r['id'] = $saved['id'];
            $r['code'] = $saved[AutoCode::field($res) ?? 'code'] ?? null;
            $r['result'] = $r['existing_id'] ? 'updated' : 'created';
        } catch (ApiProblem $e) {
            $r['errors'] = $this->messages($e);
            $r['result'] = 'error';
        }

        return $r;
    }

    /** La carga queda registrada con su archivo y el resultado de cada fila (bulk_imports). */
    private function log(UploadedFile $file, string $module, string $table, array $rows, array $n, bool $update): string
    {
        $ext = strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $fileId = FilesController::put($file, $ext === 'csv' ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $ext, strtoupper($module), 'bulk_imports');
        $uid = (string) auth()->id();
        $company = app(CompanyContext::class)->companyId;
        $ok = $n['created'] + $n['updated'];
        $id = DB::selectOne(
            "insert into bulk_imports (company_id, file_id, import_type, template_version, mode, status, total_rows, ok_rows, error_rows, skipped_rows, options, started_by, started_at, finished_at, created_by, updated_by)
             values (?, ?, 'other', 'REC-1', ?, ?, ?, ?, ?, ?, ?::jsonb, ?, now(), now(), ?, ?) returning id",
            [$company, $fileId, $update ? 'upsert' : 'create', $n['error'] === 0 ? 'completed' : ($ok === 0 ? 'failed' : 'completed_with_errors'), count($rows), $ok, $n['error'],
                $n['unchanged'] + $n['skipped'], json_encode(['module' => strtoupper($module), 'table' => $table, 'created' => $n['created'], 'updated' => $n['updated']]), $uid, $uid, $uid]
        )->id;
        DB::update('update files set entity_id = ? where id = ?', [$id, $fileId]);
        foreach (array_chunk($rows, 200) as $chunk) {
            $bind = [];
            foreach ($chunk as $r) {
                array_push($bind, $company, $id, $r['row'], json_encode(['cells' => $r['cells'], 'result' => $r['result'], 'record_id' => $r['id'] ?? $r['existing_id']], JSON_UNESCAPED_UNICODE),
                    ['created' => 'ok', 'updated' => 'ok', 'error' => 'error'][$r['result']] ?? 'skipped', $r['errors'] ? json_encode($r['errors'], JSON_UNESCAPED_UNICODE) : null, $uid, $uid);
            }
            DB::insert('insert into bulk_import_rows (company_id, bulk_import_id, row_number, payload, status, errors, created_by, updated_by) values '
                .implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?)')), $bind);
        }

        return $id;
    }

    // ── Valores ──────────────────────────────────────────────────────────────

    /** Texto de la celda → valor del campo. @return array{0: mixed, 1: ?string} */
    private function convert(array $f, string $text): array
    {
        $l = $f['label'];
        switch ($f['type']) {
            case 'enum':
                foreach ($f['options'] as $o) {
                    if (in_array(self::norm($text), [self::norm($o['label']), self::norm($o['value'])], true)) {
                        return [$o['value'], null];
                    }
                }

                return [null, "«{$l}»: «{$text}» no es una opción. Usa: ".implode(', ', array_column($f['options'], 'label')).'.'];
            case 'bool':
                $n = self::norm($text);

                return in_array($n, ['si', 's', 'x', '1', 'true', 'verdadero'], true) ? [true, null]
                    : (in_array($n, ['no', 'n', '0', 'false', 'falso'], true) ? [false, null] : [null, "«{$l}»: escribe Sí o No."]);
            case 'int':
            case 'number':
                $n = str_replace([' ', 'S/', '%'], '', $text);
                if (str_contains($n, ',')) {   // 1.234,50 o 1,234.50 o 12,5
                    $n = strrpos($n, ',') > (strrpos($n, '.') ?: -1) && ! preg_match('/^\d{1,3}(,\d{3})+$/', $n)
                        ? str_replace(['.', ','], ['', '.'], $n) : str_replace(',', '', $n);
                }
                if (! is_numeric($n) || ($f['type'] === 'int' && (float) $n !== floor((float) $n))) {
                    return [null, "«{$l}»: «{$text}» no es un número".($f['type'] === 'int' ? ' entero' : '').'.'];
                }

                return [$f['type'] === 'int' ? (int) (float) $n : (float) $n, null];
            case 'date':
                $d = self::date($text);

                return $d ? [$d, null] : [null, "«{$l}»: «{$text}» no es una fecha válida. Usa dd/mm/aaaa."];
            case 'datetime':
                [$d, $h] = is_numeric($text) ? [$text, (string) fmod((float) $text, 1)] : (preg_split('/[\sT]+/', $text, 2) + [1 => '0']);
                $d = self::date($d);
                $h = self::time($h);

                return $d && $h ? ["{$d}T{$h}:00-05:00", null] : [null, "«{$l}»: usa dd/mm/aaaa hh:mm."];
            case 'time':
                $h = self::time($text);

                return $h ? [$h, null] : [null, "«{$l}»: «{$text}» no es una hora válida. Usa hh:mm, por ejemplo 08:00."];
            case 'tags':
                return [array_values(array_filter(array_map('trim', preg_split('/[,;\n]/', $text)), fn ($x) => $x !== '')), null];
            default:
                return [$text, null];
        }
    }

    private static function date(string $t): ?string
    {
        if (is_numeric($t)) {   // número de serie de Excel
            return (float) $t > 1 && (float) $t < 100000 ? gmdate('Y-m-d', (int) ((floor((float) $t) - 25569) * 86400)) : null;
        }
        if (preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{4})$#', $t, $m)) {
            [$y, $mo, $d] = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $t, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    private static function time(string $t): ?string
    {
        if (is_numeric($t) && (float) $t >= 0 && (float) $t < 1) {
            $min = (int) round((float) $t * 1440) % 1440;

            return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
        }

        return preg_match('/^(\d{1,2}):([0-5]\d)(:[0-5]\d)?$/', trim($t), $m) && (int) $m[1] < 24 ? sprintf('%02d:%s', $m[1], $m[2]) : null;
    }

    private function refOptions(array $res, array $f): array
    {
        return $this->options[$f['name']] ??= $this->records->options($res, $f['name'], null, null, 2000);
    }

    /** Código, nombre o «código · nombre» → id. @return array{0: ?string, 1: ?string} */
    private function resolve(array $res, array $f, string $text, array $values): array
    {
        $n = self::norm($text);
        $match = fn (array $opts, bool $parts) => array_values(array_filter($opts, fn ($o) => self::norm($o['label']) === $n
            || ($parts && in_array($n, array_map(self::norm(...), explode(' · ', $o['label'])), true))));
        $opts = $this->refOptions($res, $f);
        $found = $match($opts, false) ?: $match($opts, true);
        if ($found === []) {
            // Listas largas y trabajadores por DNI: se pregunta al buscador del formulario.
            $opts = $this->records->options($res, $f['name'], $text);
            $found = $match($opts, true) ?: ($f['ref'] === 'workers' && preg_match('/^[A-Za-z0-9]{5,20}$/', $text) && count($opts) === 1 ? $opts : []);
        }
        if (count($found) > 1 && $f['ref'] === 'areas' && ! empty($values['site_id'])) {
            $in = array_column(DB::select('select id from areas where site_id = ? and deleted_at is null', [$values['site_id']]), 'id');
            $found = array_values(array_filter($found, fn ($o) => in_array($o['id'], $in, true)));
        }

        return match (count($found)) {
            1 => [$found[0]['id'], null],
            0 => [null, "«{$f['label']}»: «{$text}» no está registrado. Créalo primero o revisa cómo está escrito."],
            default => [null, "«{$f['label']}»: hay más de uno que se llama «{$text}». Usa su código."],
        };
    }

    private function format(array $f): string
    {
        return match ($f['type']) {
            'enum' => 'Elige una opción de la lista.',
            'bool' => 'Sí o No.',
            'ref' => 'Elige de la lista o escribe su código o nombre; debe estar registrado.',
            'refs' => 'Uno o varios nombres o códigos ya registrados, separados con punto y coma (;).',
            'tags' => 'Si son varios, sepáralos con comas.',
            'int' => 'Número entero.',
            'number' => 'Número.',
            'date' => 'Fecha: dd/mm/aaaa.',
            'datetime' => 'Fecha y hora: dd/mm/aaaa hh:mm.',
            'time' => 'Hora: hh:mm, por ejemplo 08:00.',
            default => '',
        };
    }

    private function counts(array $rows): array
    {
        $n = array_count_values(array_column($rows, 'action'));

        return ['total' => count($rows), 'new' => $n['create'] ?? 0, 'existing' => $n['update'] ?? 0, 'unchanged' => $n['unchanged'] ?? 0, 'with_errors' => $n['error'] ?? 0];
    }

    private function public(array $r): array
    {
        return ['row' => $r['row'], 'action' => $r['action'], 'result' => $r['result'] ?? null, 'code' => $r['code'] ?? null,
            'cells' => $r['cells'], 'changes' => array_values($r['changes']), 'errors' => array_values($r['errors'])];
    }

    private function messages(ApiProblem $e): array
    {
        $errors = $e->extra['errors'] ?? [];

        return array_values(array_unique($errors ? array_merge(...array_values($errors)) : [$e->detail ?? $e->title]));
    }

    private static function norm(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($s))));
    }

    private function fail(string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', $message, ['errors' => ['file' => [$message]]]);
    }
}
