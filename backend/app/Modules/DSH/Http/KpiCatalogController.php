<?php

namespace App\Modules\DSH\Http;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\DSH\Services\KpiCatalog;
use App\Modules\DSH\Services\KpiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catálogo de indicadores de la empresa (SCR-DSH-03 y SCR-DSH-04) y comparación entre personal propio y contratistas (SCR-DSH-05).
 *
 *  GET  /dsh/catalog                 todos los indicadores con su fórmula y su estado: activo, desactivado, bloqueado por plan,
 *                                    pendiente (sin cálculo) o con un parámetro legal por definir
 *  PUT  /dsh/catalog/{code}          umbrales verde y ámbar, y si la empresa lo usa; el global no cambia (RN-DSH-12)
 *  POST /dsh/catalog                 indicador propio: una fórmula del catálogo con el nombre y los umbrales de la empresa
 *  GET  /dsh/population              los indicadores que distinguen población, con las tres lado a lado
 *  GET  /dsh/population/contractors  un indicador contratista por contratista
 */
class KpiCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = DB::select(
            "select k.id, k.company_id, k.code, k.name, k.description, k.formula_key, k.unit, k.direction, k.granularity, k.green_threshold, k.amber_threshold, k.is_active, k.legal_parameter_key,
                    coalesce(k.required_feature, k.module_code) as module, m.name as module_name, m.plan_code, f.mode,
                    (select g.id from kpi_definitions g where g.company_id is null and g.code = k.code and g.deleted_at is null) as global_id,
                    (select p.description from legal_parameters p where p.key = k.legal_parameter_key and p.deleted_at is null order by p.company_id nulls last, p.valid_from desc limit 1) as parameter_name
               from kpi_definitions k left join modules m on m.code = coalesce(k.required_feature, k.module_code)
               left join feature_flags f on f.module_code = m.code and f.deleted_at is null
              where k.deleted_at is null and (k.company_id is not null or k.is_active) and ".KpiService::EFFECTIVE.' order by m.name nulls last, k.name');
        $goals = KpiService::goals((int) now('America/Lima')->format('Y'));
        $out = array_map(function ($k) use ($goals) {
            $pending = KpiCatalog::pending($k->formula_key);
            $missing = KpiService::missingParameter($k->legal_parameter_key);
            $locked = ! in_array($k->mode, ['enabled', 'read_only'], true);

            return [
                'code' => $k->code, 'name' => $k->name, 'module' => $k->module, 'module_name' => $k->module_name, 'formula' => KpiCatalog::formula($k->formula_key), 'unit' => $k->unit,
                'direction' => $k->direction, 'granularity' => $k->granularity, 'by_population' => KpiCatalog::byPopulation($k->formula_key), 'by_area' => KpiCatalog::byArea($k->formula_key),
                'main' => ! KpiCatalog::isMore($k->formula_key), 'custom' => $k->company_id !== null && $k->global_id === null,
                'green' => $k->green_threshold === null ? null : (float) $k->green_threshold, 'amber' => $k->amber_threshold === null ? null : (float) $k->amber_threshold,
                'is_active' => (bool) $k->is_active, 'goal' => $goals[$k->code] ?? null, 'parameter' => $k->legal_parameter_key, 'parameter_name' => $k->parameter_name,
                'state' => match (true) {
                    $locked => 'locked', $pending !== null => 'pending', ! $k->is_active => 'disabled', $missing !== null => 'missing_parameter', default => 'active',
                },
                'reason' => $locked ? null : $pending,
                'required_plan' => $locked ? KpiService::planName($k->plan_code) : null,
            ];
        }, $rows);

        return response()->json(['data' => ['items' => $out, 'can_edit' => $this->can('update'), 'can_create' => $this->can('create')]]);
    }

    public function update(Request $request, string $code): JsonResponse
    {
        $this->canOr('update', 'Tu rol no cambia los indicadores de la empresa.');
        $d = $request->validate(['green' => ['nullable', 'numeric'], 'amber' => ['nullable', 'numeric'], 'is_active' => ['required', 'boolean']],
            ['green.numeric' => 'El valor verde debe ser un número.', 'amber.numeric' => 'El valor ámbar debe ser un número.']);
        $k = DB::selectOne('select * from kpi_definitions k where k.code = ? and k.deleted_at is null and '.KpiService::EFFECTIVE, [$code]) ?? throw ApiProblem::notFound('Ese indicador no existe.');
        [$green, $amber] = $this->thresholds($d, $k->unit, $k->direction);
        $company = $this->company();
        $global = DB::selectOne('select * from kpi_definitions where code = ? and company_id is null and deleted_at is null', [$code]);
        DB::transaction(function () use ($d, $k, $global, $green, $amber, $company, $code) {
            $same = fn ($a, $b) => ($a === null ? null : (float) $a) === ($b === null ? null : (float) $b);
            if ($global && $d['is_active'] && $same($green, $global->green_threshold) && $same($amber, $global->amber_threshold)) {
                // Igual que el catálogo: no hace falta una copia de la empresa.
                DB::update('update kpi_definitions set deleted_at = now(), updated_by = ? where code = ? and company_id = ? and deleted_at is null', [$this->uid(), $code, $company]);
            } elseif (! DB::update('update kpi_definitions set green_threshold = ?, amber_threshold = ?, is_active = ?, deleted_at = null, updated_by = ? where code = ? and company_id = ?',
                [$green, $amber, $d['is_active'] ? 'true' : 'false', $this->uid(), $code, $company])) {
                $this->copy($global, $code, $global->name, $green, $amber, (bool) $d['is_active']);
            }
            $this->audit('kpi_definition_changed', $code, ['before' => ['green' => $k->green_threshold, 'amber' => $k->amber_threshold, 'is_active' => (bool) $k->is_active],
                'after' => ['green' => $green, 'amber' => $amber, 'is_active' => (bool) $d['is_active']]]);
        });

        return $this->index();
    }

    public function store(Request $request): JsonResponse
    {
        $this->canOr('create', 'Tu rol no crea indicadores.');
        $d = $request->validate(['name' => ['required', 'string', 'min:3', 'max:150'], 'base_code' => ['required', 'string', 'max:80'], 'green' => ['nullable', 'numeric'], 'amber' => ['nullable', 'numeric']],
            ['name.required' => 'Escribe el nombre del indicador.', 'name.min' => 'Escribe un nombre de al menos 3 letras.', 'base_code.required' => 'Elige qué mide.']);
        $base = DB::selectOne('select * from kpi_definitions k where k.code = ? and k.deleted_at is null and '.KpiService::EFFECTIVE, [$d['base_code']]);
        if (! $base || KpiCatalog::pending($base->formula_key) !== null) {
            throw $this->invalid('base_code', 'Elige un indicador que el sistema ya calcula.');
        }
        if (DB::selectOne('select 1 as ok from kpi_definitions k where lower(k.name) = lower(?) and k.deleted_at is null and '.KpiService::EFFECTIVE, [trim($d['name'])])) {
            throw $this->invalid('name', 'Ya hay un indicador con ese nombre.');
        }
        [$green, $amber] = $this->thresholds($d, $base->unit, $base->direction);
        $code = 'propio_'.Str::lower(Str::random(10));
        DB::transaction(function () use ($base, $code, $d, $green, $amber) {
            $this->copy($base, $code, trim($d['name']), $green, $amber, true);
            $this->audit('kpi_definition_created', $code, ['name' => trim($d['name']), 'base' => $base->code]);
        });

        return $this->index()->setStatusCode(201);
    }

    public function population(Request $request): JsonResponse
    {
        [$year, $site] = $this->period($request);
        $codes = array_column(array_filter(KpiService::available(), fn ($k) => KpiCatalog::byPopulation($k->formula_key)), 'code');
        $by = [];
        foreach (['own', 'contractor', 'all'] as $p) {
            $by[$p] = array_column($codes ? DashboardController::closedValues($this->service()->forPopulation($p)->overview($year, $site, null, $codes), $year, $site, $p) : [], null, 'code');
        }
        $pick = fn (array $k) => array_intersect_key($k, array_flip(['value', 'label', 'numerator', 'denominator', 'basis', 'color']));

        return response()->json(['data' => ['year' => $year, 'includes_contractors' => \App\Modules\EST\StatsPopulation::includesContractors(),
            'items' => array_values(array_map(fn ($k) => ['code' => $k['code'], 'name' => $k['name'], 'unit' => $k['unit'], 'module_name' => $k['module_name'], 'main' => $k['main'],
                'own' => $pick($k), 'contractor' => $pick($by['contractor'][$k['code']]), 'all' => $pick($by['all'][$k['code']])], $by['own']))]]);
    }

    public function contractors(Request $request): JsonResponse
    {
        [$year, $site] = $this->period($request);
        $code = (string) $request->query('code');
        $k = collect(KpiService::available())->firstWhere('code', $code);
        if (! $k || ! KpiCatalog::byPopulation($k->formula_key)) {
            throw ApiProblem::badRequest('Ese indicador no se separa por contratista.');
        }
        $out = [];
        foreach (DB::select("select id, coalesce(nullif(trade_name, ''), legal_name) as name from contractors where deleted_at is null and status in ('onboarding', 'active', 'suspended', 'blocked') order by 2 limit 300") as $c) {
            $v = $this->service()->forPopulation('contractor', $c->id)->overview($year, $site, null, [$code])[0];
            $out[] = ['id' => $c->id, 'name' => $c->name, 'value' => $v['value'], 'label' => $v['label'], 'numerator' => $v['numerator'], 'denominator' => $v['denominator'], 'basis' => $v['basis']];
        }

        return response()->json(['data' => ['code' => $code, 'name' => $k->name, 'items' => $out]]);
    }

    private function service(): KpiService
    {
        return (new KpiService)->forAreas(Scope::areaMode() ? Scope::areaIds() : [])->forSites(Scope::siteIds());
    }

    /** @return array{0: int, 1: string|null} */
    private function period(Request $request): array
    {
        $current = (int) now('America/Lima')->format('Y');
        $year = (int) ($request->query('year') ?: $current);
        if ($year < 2000 || $year > $current) {
            throw ApiProblem::badRequest('Elige un año entre 2000 y el actual.');
        }
        $site = $request->query('site_id') ?: null;
        if ($site !== null && (! Str::isUuid($site) || ! DB::selectOne('select 1 as ok from sites where id = ? and deleted_at is null', [$site]))) {
            throw ApiProblem::notFound('La sede no existe.');
        }
        Scope::assertSite($site);

        return [$year, $site];
    }

    /** @return array{0: float|null, 1: float|null} */
    private function thresholds(array $d, ?string $unit, string $direction): array
    {
        $green = isset($d['green']) ? (float) $d['green'] : null;
        $amber = isset($d['amber']) ? (float) $d['amber'] : null;
        if ($green === null && $amber !== null) {
            throw $this->invalid('green', 'Escribe también el valor verde.');
        }
        if ($direction === 'target' && $green !== null) {
            throw $this->invalid('green', 'Este indicador es informativo: no lleva colores.');
        }
        if ($unit === '%' && (($green !== null && ($green < 0 || $green > 100)) || ($amber !== null && ($amber < 0 || $amber > 100)))) {
            throw $this->invalid('green', 'Los valores van de 0 a 100 %.');
        }
        if ($green !== null && $amber !== null && ($direction === 'lower_better' ? $amber < $green : $amber > $green)) {
            throw $this->invalid('amber', $direction === 'lower_better' ? 'El ámbar no puede ser menor que el verde.' : 'El ámbar no puede ser mayor que el verde.');
        }

        return [$green, $amber];
    }

    private function copy(object $base, string $code, string $name, ?float $green, ?float $amber, bool $active): void
    {
        DB::insert('insert into kpi_definitions (company_id, code, name, description, module_code, formula_key, unit, direction, green_threshold, amber_threshold, granularity, required_feature,
                        legal_parameter_key, is_active, created_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->company(), $code, $name, $base->description, $base->module_code, $base->formula_key, $base->unit, $base->direction, $green, $amber, $base->granularity, $base->required_feature,
                $base->legal_parameter_key, $active ? 'true' : 'false', $this->uid()]);
    }

    private function audit(string $action, string $code, array $changes): void
    {
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
                    values (?, ?, ?, 'user', ?, 'DSH', 'kpi_definitions', null, ?::jsonb)",
            [$this->company(), $this->uid(), app(CompanyContext::class)->roleCode, $action, json_encode(['code' => $code] + $changes, JSON_UNESCAPED_UNICODE)]);
    }

    private function invalid(string $field, string $message): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los datos', $message, ['errors' => [$field => [$message]]]);
    }

    private function can(string $action): bool
    {
        return in_array('dsh.kpi_definitions.'.$action, Permissions::effective(), true);
    }

    private function canOr(string $action, string $message): void
    {
        if (! $this->can($action)) {
            throw ApiProblem::forbidden($message);
        }
    }

    private function company(): string
    {
        return app(CompanyContext::class)->companyId;
    }

    private function uid(): string
    {
        return (string) auth()->id();
    }
}
