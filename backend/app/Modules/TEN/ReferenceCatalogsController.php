<?php

namespace App\Modules\TEN;

use App\Core\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Modules\REG\RegistersController;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\TRB\SheetReader;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Catálogos de referencia de la plataforma que las fichas no traen (se cargan vacíos; los cambia solo el Dueño y cada cambio
 * queda en la bitácora de la plataforma):
 *  GET   /internal/catalogs/reference                     resumen: ubigeo cargado, trabajos prohibidos para menores, columnas de registros
 *  GET   /internal/catalogs/reference/ubigeo?q=           búsqueda en el ubigeo cargado
 *  POST  /internal/catalogs/reference/ubigeo              {file} importa el archivo oficial del INEI (Excel o CSV) y reemplaza el catálogo
 *  POST  /internal/catalogs/reference/minor-jobs          {description, legal_reference?}  M-VUL RN-VUL-03
 *  PATCH /internal/catalogs/reference/minor-jobs/{id}     {description?, legal_reference?, is_active?, to_confirm?}
 *  PUT   /internal/catalogs/reference/reg-columns         {columns: {tipo: [columnas]}, reason}  M-REG RN-REG-02 (parámetro reg_required_columns)
 * Para las empresas: GET /ten/ubigeo?q= o ?code= (buscar el código de una sede).
 */
class ReferenceCatalogsController extends Controller
{
    public function __construct(private readonly AccountsService $accounts) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    public function summary(): JsonResponse
    {
        $u = $this->db()->selectOne('select count(*) as n, max(loaded_at) as loaded_at, max(source) as source from ubigeo_districts');

        return response()->json(['data' => [
            'ubigeo' => ['count' => (int) $u->n, 'loaded_at' => $u->loaded_at, 'source' => $u->source],
            'minor_jobs' => $this->db()->select('select id, description, legal_reference, to_confirm, is_active, updated_at from minor_prohibited_jobs where deleted_at is null order by is_active desc, description'),
            'reg' => ['types' => RegistersController::TYPES, 'columns' => RegistersController::formatColumns(), 'required' => RegistersController::requiredColumns()],
        ]]);
    }

    public function ubigeo(Request $request): JsonResponse
    {
        return response()->json(['data' => self::search($this->db(), (string) $request->query('q', ''), (string) $request->query('code', ''))]);
    }

    /** Para la empresa (GET /ten/ubigeo): el mismo buscador, con su conexión. */
    public function lookup(Request $request): JsonResponse
    {
        return response()->json(['data' => self::search(DB::connection(), (string) $request->query('q', ''), (string) $request->query('code', ''))]);
    }

    /** Búsqueda en el catálogo (por código exacto o por nombre de distrito, provincia o departamento). */
    public static function search(ConnectionInterface $db, string $q, string $code = ''): array
    {
        if (preg_match('/^\d{2,6}$/', $code)) {
            return $db->select('select code, department, province, district from ubigeo_districts where code like ? order by code limit 50', [$code.'%']);
        }
        $q = trim(mb_substr($q, 0, 60));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q).'%';

        return $db->select("select code, department, province, district from ubigeo_districts
                             where district ilike ? or province ilike ? or department ilike ? or code like ?
                             order by (district ilike ?) desc, department, province, district limit 50", [$like, $like, $like, $like, $q.'%']);
    }

    public function importUbigeo(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']], ['file.required' => 'Elige el archivo del INEI (Excel o CSV).', 'file.max' => 'El archivo pesa más de 10 MB.']);
        $file = $request->file('file');
        $name = $file->getClientOriginalName();
        if (! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xlsx', 'csv', 'txt'], true)) {
            $this->fail('file', 'Sube el archivo en Excel (.xlsx) o CSV.');
        }
        $rows = SheetReader::read($file->getRealPath(), $name);
        // Cabecera: la primera fila que nombra el ubigeo y el distrito (el archivo del INEI puede traer títulos antes).
        $norm = fn ($s) => strtolower(strtr(trim((string) $s), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u']));
        $map = null;
        foreach ($rows as $n => $r) {
            $h = array_map($norm, $r);
            $find = fn (array $words) => array_key_first(array_filter($h, fn ($c) => array_filter($words, fn ($w) => str_contains($c, $w)) !== []));
            $cols = ['code' => $find(['ubigeo', 'codigo']), 'department' => $find(['departamento']), 'province' => $find(['provincia']), 'district' => $find(['distrito'])];
            if (! in_array(null, $cols, true)) {
                $map = [$n, $cols];
                break;
            }
        }
        if (! $map) {
            $this->fail('file', 'No encontramos las columnas Ubigeo (o Código), Departamento, Provincia y Distrito.');
        }
        [$headerRow, $cols] = $map;
        $items = [];
        $bad = 0;
        foreach ($rows as $n => $r) {
            if ($n <= $headerRow) {
                continue;
            }
            $code = preg_replace('/\D/', '', (string) ($r[$cols['code']] ?? ''));
            // Excel quita el cero inicial de los códigos (010101 → 10101).
            $code = strlen($code) === 5 ? '0'.$code : $code;
            $vals = array_map(fn ($k) => trim((string) ($r[$cols[$k]] ?? '')), ['department' => 'department', 'province' => 'province', 'district' => 'district']);
            if (strlen($code) !== 6 || in_array('', $vals, true)) {
                $bad += trim(implode('', $r)) === '' ? 0 : 1;

                continue;
            }
            $items[$code] = [$code, mb_substr($vals['department'], 0, 120), mb_substr($vals['province'], 0, 120), mb_substr($vals['district'], 0, 120)];
        }
        if ($items === []) {
            $this->fail('file', 'El archivo no tiene filas válidas (código de 6 dígitos con departamento, provincia y distrito).');
        }
        $actor = $request->user()->id;
        $source = mb_substr($name, 0, 200);
        $before = (int) $this->db()->selectOne('select count(*) as n from ubigeo_districts')->n;
        $this->db()->transaction(function () use ($items, $actor, $source) {
            $this->db()->delete('delete from ubigeo_districts');
            foreach (array_chunk(array_values($items), 500) as $chunk) {
                $this->db()->insert('insert into ubigeo_districts (code, department, province, district, source, loaded_by) values '
                    .implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)')),
                    array_merge(...array_map(fn ($i) => [...$i, $source, $actor], $chunk)));
            }
        });
        $this->accounts->audit($actor, 'ubigeo_catalog_imported', 'ubigeo_districts', null, ['file' => $source, 'before' => $before, 'after' => count($items), 'skipped' => $bad]);

        return response()->json(['data' => ['loaded' => count($items), 'skipped' => $bad]]);
    }

    public function createMinorJob(Request $request): JsonResponse
    {
        $d = $this->jobData($request, true);
        $id = $this->db()->selectOne('insert into minor_prohibited_jobs (description, legal_reference, created_by, updated_by) values (?, ?, ?, ?) returning id',
            [$d['description'], $d['legal_reference'] ?? null, $request->user()->id, $request->user()->id])->id;
        $this->accounts->audit($request->user()->id, 'minor_job_created', 'minor_prohibited_jobs', $id, $d);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function updateMinorJob(Request $request, string $id): JsonResponse
    {
        $before = $this->db()->selectOne('select description, legal_reference, is_active, to_confirm from minor_prohibited_jobs where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('Ese trabajo no está en la lista.');
        $d = $this->jobData($request, false);
        if ($d === []) {
            $this->fail('description', 'No hay cambios.');
        }
        $this->db()->table('minor_prohibited_jobs')->where('id', $id)->update($d + ['updated_by' => $request->user()->id]);
        $this->accounts->audit($request->user()->id, 'minor_job_updated', 'minor_prohibited_jobs', $id, ['before' => (array) $before, 'after' => $d]);

        return response()->json(['data' => ['id' => $id]]);
    }

    public function saveRegColumns(Request $request): JsonResponse
    {
        $d = $request->validate([
            'columns' => ['present', 'array'],
            'columns.*' => ['array', 'max:40'],
            'columns.*.*' => ['string', 'max:200'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
        ], ['reason.required' => 'Explica el motivo (por ejemplo, quién validó las columnas).', 'reason.min' => 'Detalla un poco más el motivo.']);
        $known = RegistersController::formatColumns();
        $clean = [];
        foreach ($d['columns'] as $type => $cols) {
            if (! isset($known[$type])) {
                $this->fail('columns', 'Ese registro no existe.');
            }
            if ($unknown = array_diff($cols, $known[$type])) {
                $this->fail('columns', 'Columnas que no están en el formato: '.implode(', ', $unknown).'.');
            }
            if ($cols) {
                $clean[$type] = array_values(array_unique($cols));
            }
        }
        $value = $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : 'por_definir';
        $actor = $request->user()->id;
        $db = $this->db();
        $cur = $db->selectOne("select * from legal_parameters where company_id is null and key = 'reg_required_columns' and deleted_at is null
                                 and valid_from <= current_date and (valid_to is null or valid_to >= current_date) order by valid_from desc limit 1")
            ?? throw ApiProblem::notFound('Falta el parámetro reg_required_columns: corre las migraciones.');
        $db->transaction(function () use ($db, $cur, $value, $actor) {
            if ($cur->valid_from >= date('Y-m-d')) {
                $db->update('update legal_parameters set value = ?, to_confirm = true, confirmed_by = null, confirmed_at = null, updated_by = ? where id = ?', [$value, $actor, $cur->id]);

                return;
            }
            $db->update('update legal_parameters set valid_to = current_date - 1, updated_by = ? where id = ?', [$actor, $cur->id]);
            $db->insert("insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_norm_id, legal_reference, source, sector, valid_from, to_confirm, created_by)
                         values (null, ?, ?, ?, ?, ?, ?, ?, 'panel', ?, current_date, true, ?)",
                [$cur->key, $value, $cur->value_type, $cur->unit, $cur->description, $cur->legal_norm_id, $cur->legal_reference, $cur->sector, $actor]);
        });
        $this->accounts->audit($actor, 'legal_parameter_versioned', 'legal_parameters', $cur->id, ['key' => 'reg_required_columns', 'before' => ['value' => $cur->value], 'after' => ['value' => $value]], $d['reason']);

        return response()->json(['data' => ['required' => RegistersController::requiredColumns()]]);
    }

    private function jobData(Request $request, bool $create): array
    {
        $d = $request->validate([
            'description' => [$create ? 'required' : 'sometimes', 'string', 'min:5', 'max:500'],
            'legal_reference' => ['sometimes', 'nullable', 'string', 'max:300'],
            'is_active' => ['sometimes', 'boolean'],
            'to_confirm' => ['sometimes', 'boolean'],
        ], ['description.required' => 'Describe el trabajo prohibido.', 'description.min' => 'Describe un poco más el trabajo.']);
        if (isset($d['description'])) {
            $d['description'] = trim($d['description']);
        }

        return $d;
    }

    private function fail(string $field, string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $message, ['errors' => [$field => [$message]]]);
    }
}
