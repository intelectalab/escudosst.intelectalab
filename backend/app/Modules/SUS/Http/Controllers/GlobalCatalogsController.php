<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Core\Support\RichText;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Catálogos globales que mantiene el Dueño de la plataforma (el equipo los consulta; cada cambio queda en audit_logs):
 *  - M-ISO permisos (platform_owner): normas ISO y sus cláusulas con los módulos que las cubren.
 *  - M-DSH permisos (platform_owner): definiciones globales de KPI (kpi_definitions sin empresa). Un KPI nuevo usa una de las
 *    fórmulas que el sistema sabe calcular (formula_key de los KPI existentes).
 */
class GlobalCatalogsController extends Controller
{
    public function __construct(private readonly AccountsService $accounts) {}

    private function p(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    public function iso(): JsonResponse
    {
        $std = $this->p()->select('select id, code, name, version_year, description from iso_standards where deleted_at is null order by code');
        $cl = $this->p()->select('select id, iso_standard_id, clause_code, title, parent_clause_code, description, mapped_modules, sort_order from iso_clauses
                                   where deleted_at is null order by iso_standard_id, sort_order, clause_code');
        foreach ($cl as $c) {
            $c->mapped_modules = array_values(array_filter(explode(',', trim((string) $c->mapped_modules, '{}'))));
        }
        foreach ($std as $s) {
            $s->clauses = array_values(array_filter($cl, fn ($c) => $c->iso_standard_id === $s->id));
        }

        return response()->json(['data' => $std]);
    }

    public function saveStandard(Request $request, ?string $id = null): JsonResponse
    {
        $d = $request->validate([
            // La tabla solo admite estas tres normas (M-ISO §14: ISO 27001 espera decisión); ya vienen sembradas.
            'code' => [$id ? 'prohibited' : 'required', 'in:ISO45001,ISO9001,ISO14001'],
            'name' => [$id ? 'sometimes' : 'required', 'string', 'min:3', 'max:200'],
            'version_year' => ['nullable', 'integer', 'between:1980,2100'],
            'description' => ['nullable', 'string', 'max:20000'],
        ], ['code.required' => 'Escribe el código (ej.: ISO45001).', 'code.in' => 'Por ahora el sistema admite solo ISO 45001, ISO 9001 e ISO 14001.',
            'code.prohibited' => 'El código de la norma no se cambia.', 'name.required' => 'Escribe el nombre de la norma.']);
        if (! $id && $this->p()->selectOne('select 1 from iso_standards where code = ? and deleted_at is null', [$d['code']])) {
            throw ValidationException::withMessages(['code' => 'Esa norma ya está en el catálogo: edítala.']);
        }
        $d = self::richDescription($d);
        $me = (string) auth()->id();
        if ($id) {
            $this->exists('iso_standards', $id);
            $sets = self::sets($d);
            $this->p()->update("update iso_standards set {$sets}, updated_at = now(), updated_by = ? where id = ?", [...array_values($d), $me, $id]);
        } else {
            $id = $this->p()->selectOne('insert into iso_standards (code, name, version_year, description, created_by) values (?, ?, ?, ?, ?) returning id',
                [$d['code'], $d['name'], $d['version_year'] ?? null, $d['description'] ?? null, $me])->id;
        }
        $this->accounts->audit($me, 'iso_standard_saved', 'iso_standards', $id, $d);

        return response()->json(['data' => ['id' => $id]], $request->isMethod('post') ? 201 : 200);
    }

    public function saveClause(Request $request, ?string $id = null): JsonResponse
    {
        $d = $request->validate([
            'iso_standard_id' => [$id ? 'prohibited' : 'required', 'uuid'],
            'clause_code' => [$id ? 'sometimes' : 'required', 'string', 'max:20'],
            'title' => [$id ? 'sometimes' : 'required', 'string', 'min:3', 'max:300'],
            'parent_clause_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:20000'],
            'mapped_modules' => ['nullable', 'array', 'max:30'], 'mapped_modules.*' => ['string', 'regex:/^[A-Z]{3}$/'],
            'sort_order' => ['nullable', 'integer', 'between:0,9999'],
        ], ['clause_code.required' => 'Escribe el número de la cláusula (ej.: 6.1.2).', 'title.required' => 'Escribe el título de la cláusula.',
            'mapped_modules.*.regex' => 'Los módulos van con su código de tres letras (ej.: IPC).']);
        $d = self::richDescription($d);
        $me = (string) auth()->id();
        if (isset($d['clause_code'])) {
            $std = $id ? $this->p()->selectOne('select iso_standard_id from iso_clauses where id = ?', [$id])?->iso_standard_id : $d['iso_standard_id'];
            if ($this->p()->selectOne('select 1 from iso_clauses where iso_standard_id = ? and clause_code = ? and deleted_at is null and id is distinct from ?::uuid',
                [$std, trim($d['clause_code']), $id])) {
                throw ValidationException::withMessages(['clause_code' => 'Esa norma ya tiene una cláusula con ese número.']);
            }
        }
        if (array_key_exists('mapped_modules', $d)) {
            $d['mapped_modules'] = '{'.implode(',', array_unique($d['mapped_modules'] ?? [])).'}';
        }
        if ($id) {
            $this->exists('iso_clauses', $id);
            $sets = self::sets($d);
            $this->p()->update("update iso_clauses set {$sets}, updated_at = now(), updated_by = ? where id = ?", [...array_values($d), $me, $id]);
        } else {
            $this->exists('iso_standards', $d['iso_standard_id']);
            $id = $this->p()->selectOne('insert into iso_clauses (iso_standard_id, clause_code, title, parent_clause_code, description, mapped_modules, sort_order, created_by)
                                          values (?, ?, ?, ?, ?, ?, coalesce(?, 0), ?) returning id',
                [$d['iso_standard_id'], $d['clause_code'], $d['title'], $d['parent_clause_code'] ?? null, $d['description'] ?? null, $d['mapped_modules'] ?? '{}', $d['sort_order'] ?? null, $me])->id;
        }
        $this->accounts->audit($me, 'iso_clause_saved', 'iso_clauses', $id, $d);

        return response()->json(['data' => ['id' => $id]], $request->isMethod('post') ? 201 : 200);
    }

    public function kpis(): JsonResponse
    {
        return response()->json(['data' => $this->p()->select(
            'select id, code, name, description, module_code, formula_key, unit, direction, green_threshold, amber_threshold, granularity, legal_parameter_key, is_active
               from kpi_definitions where company_id is null and deleted_at is null order by module_code nulls first, code')]);
    }

    public function saveKpi(Request $request, ?string $id = null): JsonResponse
    {
        $formulas = array_column($this->p()->select('select distinct formula_key from kpi_definitions where company_id is null and formula_key is not null'), 'formula_key');
        $d = $request->validate([
            'code' => [$id ? 'prohibited' : 'required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'formula_key' => [$id ? 'prohibited' : 'required', 'in:'.implode(',', $formulas)],
            'name' => [$id ? 'sometimes' : 'required', 'string', 'min:3', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'module_code' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'unit' => ['nullable', 'string', 'max:20'],
            'direction' => [$id ? 'sometimes' : 'required', 'in:higher_better,lower_better,target'],
            'green_threshold' => ['nullable', 'numeric'],
            'amber_threshold' => ['nullable', 'numeric'],
            'granularity' => ['sometimes', 'in:daily,monthly,quarterly,yearly'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['code.regex' => 'El código va en minúsculas, números y guion bajo.', 'formula_key.in' => 'Elige una fórmula que el sistema sabe calcular.']);
        $me = (string) auth()->id();
        if (array_key_exists('is_active', $d)) {
            $d['is_active'] = $d['is_active'] ? 'true' : 'false';
        }
        if ($id) {
            $this->exists('kpi_definitions', $id, 'company_id is null');
            $sets = self::sets($d);
            $this->p()->update("update kpi_definitions set {$sets}, updated_at = now(), updated_by = ? where id = ?", [...array_values($d), $me, $id]);
        } else {
            if ($this->p()->selectOne('select 1 as ok from kpi_definitions where company_id is null and code = ? and deleted_at is null', [$d['code']])) {
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Hay campos por corregir.', ['errors' => ['code' => ['Ya existe un KPI con ese código.']]]);
            }
            $id = $this->p()->selectOne("insert into kpi_definitions (company_id, code, name, description, module_code, formula_key, unit, direction, green_threshold, amber_threshold, granularity, is_active, created_by)
                                          values (null, ?, ?, ?, ?, ?, ?, ?, ?, ?, coalesce(?, 'monthly'), true, ?) returning id",
                [$d['code'], $d['name'], $d['description'] ?? null, $d['module_code'] ?? null, $d['formula_key'], $d['unit'] ?? null, $d['direction'],
                    $d['green_threshold'] ?? null, $d['amber_threshold'] ?? null, $d['granularity'] ?? null, $me])->id;
        }
        $this->accounts->audit($me, 'kpi_definition_saved', 'kpi_definitions', $id, $d);

        return response()->json(['data' => ['id' => $id]], $request->isMethod('post') ? 201 : 200);
    }

    private function exists(string $table, string $id, string $extra = 'true'): void
    {
        if (! $this->p()->selectOne("select 1 as ok from {$table} where id = ? and deleted_at is null and {$extra}", [$id])) {
            throw ApiProblem::notFound('El registro no existe.');
        }
    }

    /** La descripción de la norma o la cláusula se escribe con la barra de formato: se guarda el HTML limpio, hasta 2000 caracteres de texto. */
    /** «col = ?, …» del PATCH. Sin ningún campo válido responde 422 (no arma un UPDATE vacío que termina en 500). */
    private static function sets(array $d): string
    {
        if ($d === []) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'No llegó ningún dato para cambiar.', ['errors' => ['data' => ['No llegó ningún dato para cambiar.']]]);
        }

        return implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($d)));
    }

    private static function richDescription(array $d): array
    {
        if (array_key_exists('description', $d)) {
            $raw = trim((string) $d['description']);
            $d['description'] = $raw === '' || RichText::textLength($raw) === 0 ? null
                : RichText::forSave($raw, 0, 2000, fn (string $m) => throw ValidationException::withMessages(['description' => $m]));
        }

        return $d;
    }
}
