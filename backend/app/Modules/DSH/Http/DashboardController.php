<?php

namespace App\Modules\DSH\Http;

use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Modules\DSH\Services\KpiCatalog;
use App\Modules\DSH\Services\KpiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tablero principal de la empresa (SCR-DSH-01):
 *
 *  GET /dsh/overview?year=2026&site_id=   indicadores con semáforo, alertas para actuar y conteos base
 *  GET /dsh/group?year=2026                 tablero consolidado (SCR-DSH-04): empresas × indicadores del usuario
 *
 * El consolidado incluye solo las empresas donde el usuario tiene una membresía activa con permiso de ver el
 * tablero y el módulo DSH habilitado; cada empresa se calcula con su propio contexto RLS (nunca se mezclan datos).
 * Si el rol es consultor, solo cuentan las empresas con asignación vigente (RN-DSH-07).
 */
class DashboardController extends Controller
{
    /** Tipos de widget que se pueden elegir en el editor (M-DSH §5 y SCR-DSH-03). */
    private const WIDGETS = ['card', 'line', 'bar', 'traffic_light'];

    public function __construct(private KpiService $kpis) {}

    public function overview(Request $request): JsonResponse
    {
        $current = (int) DB::selectOne("select extract(year from now() at time zone 'America/Lima')::int as y")->y;
        $year = (int) ($request->query('year') ?: $current);
        if ($year < 2000 || $year > $current) {
            throw ApiProblem::badRequest('Elige un año entre 2000 y el actual.');
        }
        $site = $request->query('site_id');
        if ($site !== null && $site !== '') {
            if (! Str::isUuid($site) || ! DB::selectOne('select 1 as ok from sites where id = ? and deleted_at is null', [$site])) {
                throw ApiProblem::notFound('La sede no existe.');
            }
        } else {
            $site = null;
        }
        // M-DSH criterio 3 / docs/03 §3: con alcance por sede/área la sede elegida debe ser del alcance y los valores
        // se calculan solo con los registros del alcance (App\Core\Auth\Scope).
        Scope::assertSite($site);

        // M-DSH: el jefe de área ve solo los indicadores de su área (y subáreas) según el alcance de su acceso.
        $areas = Scope::restricted() ? (Scope::areaMode() ? Scope::areaIds() : []) : $this->leadAreas();
        $areaFilter = $request->query('area_id');
        if ($areaFilter !== null && $areaFilter !== '') {
            if (! Str::isUuid($areaFilter) || ! DB::selectOne('select 1 as ok from areas where id = ? and deleted_at is null', [$areaFilter])) {
                throw ApiProblem::notFound('El área no existe.');
            }
            if ($areas && ! in_array($areaFilter, $areas, true)) {
                throw ApiProblem::forbidden('El área elegida está fuera de tu alcance.');
            }
            $selectedAreas = array_column(DB::select(
                'with recursive t as (select id from areas where id = ?::uuid and deleted_at is null
                  union select a.id from areas a join t on a.parent_area_id = t.id where a.deleted_at is null) select id from t',
                [$areaFilter]
            ), 'id');
            $areas = $areas ? array_values(array_intersect($areas, $selectedAreas)) : $selectedAreas;
        } else {
            $areaFilter = null;
        }
        // Filtro de población (ESC-DSH-04): lo que distingue personal propio de contratistas se recalcula; el resto lo indica.
        $population = $request->query('population') ?: null;
        if ($population !== null && ! in_array($population, ['all', 'own', 'contractor'], true)) {
            throw ApiProblem::badRequest('Elige toda la fuerza laboral, personal propio o contratistas.');
        }
        $kpis = $this->kpis->forAreas($areas)->forSites(Scope::siteIds())->forPopulation($population)->overview($year, $site, null, $request->query('set') === 'all' ? 'all' : 'main');
        // M-DSH §7 paso 4 y RN-DSH-06: un año terminado se muestra con los valores cerrados al 31 de diciembre (kpi_snapshots), que
        // no cambian aunque después se edite un registro, salvo reproceso explícito. El año en curso es provisional (al día de hoy).
        $periodStatus = $year === $current ? 'provisional' : 'live';
        if ($year < $current && ! $areas) {
            $found = false;
            $kpis = self::closedValues($kpis, $year, $site, $population, $found);
            $periodStatus = $found ? 'closed' : $periodStatus;
        }

        $goals = KpiService::goals($year);
        $kpis = array_map(fn ($k) => $k + ['goal' => $goals[$k['code']] ?? null], $kpis);
        $areaOptions = DB::select(
            "select a.id, a.name, a.site_id, s.name as site_name from areas a left join sites s on s.id = a.site_id where a.deleted_at is null and a.status = 'active'"
            .Scope::andSql('a.site_id', 'a.id', true)
            .($site ? ' and a.site_id = ?::uuid' : '')
            .' order by s.name nulls last, a.name',
            $site ? [$site] : []
        );

        return response()->json(['data' => [
            'company_name' => app(CompanyContext::class)->companyName,
            'year' => $year,
            'site_id' => $site,
            'area_id' => $areaFilter,
            'areas' => $areas && ! $areaFilter ? DB::select('select id, name from areas where id = any(?::uuid[]) order by name', ['{'.implode(',', $areas).'}']) : null,
            'area_options' => $areaOptions,
            'kpis' => $kpis,
            'population' => $population,
            'period_status' => $periodStatus,
            'alerts' => $year === $current ? $this->kpis->alerts() : [],
            'counts' => $this->kpis->counts(),
            'sites' => DB::select("select id, name from sites s where deleted_at is null and status = 'active'".Scope::andSql('s.id', null, true).' order by is_main desc, name'),
        ]]);
    }

    /** Año terminado: cada indicador toma el valor guardado al cierre de diciembre de su población (RN-DSH-06). Sin cierre guardado, queda el calculado. */
    public static function closedValues(array $kpis, int $year, ?string $site, ?string $population, bool &$found = false): array
    {
        if ($year >= (int) now('America/Lima')->format('Y') || Scope::restricted()) {
            return $kpis;
        }
        [$popSql, $popBind] = KpiService::snapshotPopulation($population);
        $closed = collect(DB::select(
            "select k.code, s.value, s.numerator, s.denominator, s.status_color, s.details from kpi_snapshots s join kpi_definitions k on k.id = s.kpi_definition_id
              where s.period_start = ? and s.site_id is not distinct from ?::uuid and s.area_id is null and s.status = 'closed' and s.deleted_at is null{$popSql} order by s.computed_at",
            [$year.'-12-01', $site, ...$popBind]))->keyBy('code');
        $found = $closed->isNotEmpty();
        foreach ($kpis as &$k) {
            if ($c = $closed->get($k['code'] ?? '')) {
                $det = json_decode((string) $c->details, true) ?: [];
                $k = ['value' => $c->value === null ? null : (float) $c->value, 'numerator' => $c->numerator === null ? null : (float) $c->numerator,
                    'denominator' => $c->denominator === null ? null : (float) $c->denominator, 'color' => $c->status_color,
                    'label' => $det['label'] ?? $k['label'] ?? null, 'basis' => $det['basis'] ?? $k['basis'] ?? null] + $k;
            }
        }

        return $kpis;
    }

    /** Áreas del alcance del jefe de área, con sus subáreas; vacío para los demás roles. @return list<string> */
    private function leadAreas(): array
    {
        $ctx = app(\App\Core\Tenancy\CompanyContext::class);
        $base = DB::selectOne('select coalesce(r.base_role_code, r.code) as base from memberships m join roles r on r.id = m.role_id where m.id = ?', [$ctx->membershipId])?->base;
        if ($base !== 'area_lead') {
            return [];
        }
        $roots = array_column(DB::select("select area_id from membership_scopes where membership_id = ? and scope_type = 'area' and area_id is not null and deleted_at is null", [$ctx->membershipId]), 'area_id');
        if (! $roots) {
            $roots = array_column(DB::select('select a.id from areas a join workers w on w.id = a.manager_worker_id join memberships m on m.worker_id = w.id where m.id = ? and a.deleted_at is null', [$ctx->membershipId]), 'id');
        }
        if (! $roots) {
            return ['00000000-0000-0000-0000-000000000000'];   // sin área asignada: no ve datos de otras áreas
        }

        return array_column(DB::select('with recursive t as (select id from areas where id = any(?::uuid[]) and deleted_at is null
                                          union select a.id from areas a join t on a.parent_area_id = t.id where a.deleted_at is null) select id from t', ['{'.implode(',', $roots).'}']), 'id');
    }

    /**
     * GET /dsh/clients — inicio de la consultora: sus clientes con asignación vigente y lo que cada uno tiene pendiente (mismas
     * alertas del tablero de cada empresa), sin calcular los indicadores.
     */
    public function clients(): JsonResponse
    {
        $active = app(CompanyContext::class)->companyId;
        $rows = $this->eachCompany(fn (object $m) => $m->role_code !== 'consultant' ? null : [
            'company_id' => $m->company_id, 'name' => $m->company_name, 'is_active' => $m->company_id === $active,
            'alerts' => (new KpiService)->forAreas(Scope::areaMode() ? Scope::areaIds() : [])->forSites(Scope::siteIds())->alerts(),
        ]);

        return response()->json(['data' => $rows])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Recorre las empresas donde la persona puede ver el tablero, cada una con su propio contexto y alcance; al terminar
     * vuelve a la empresa activa. $fn devuelve la fila o null para omitirla.
     *
     * @param  callable(object): ?array  $fn
     * @return list<array<string, mixed>>
     */
    private function eachCompany(callable $fn): array
    {
        $active = app(CompanyContext::class)->companyId;
        $rows = [];
        try {
            foreach (DB::select('select membership_id, company_id, company_name, ruc, split_part(role_code, \':\', 1) as role_code from app_my_memberships() order by company_name') as $m) {
                DbContext::setCompany($m->company_id);
                $can = DB::selectOne(
                    "select 1 as ok from memberships ms
                       join role_permissions rp on rp.role_id = ms.role_id
                       join permissions p on p.id = rp.permission_id and p.deleted_at is null and p.code = 'dsh.dashboards.read'
                       join feature_flags f on f.module_code = 'DSH' and f.deleted_at is null and f.mode in ('enabled','read_only')
                      where ms.id = ?", [$m->membership_id]);
                if (! $can) {
                    continue;
                }
                if ($m->role_code === 'consultant' && ! DB::selectOne(
                    "select 1 as ok from consultant_assignments where consultant_user_id = app_user_id() and status = 'active' and deleted_at is null
                        and starts_on <= current_date and (ends_on is null or ends_on >= current_date)")) {
                    continue;
                }
                // docs/03 §3: en cada empresa se aplica el alcance por sede/área de la membresía que el usuario tiene en ella.
                $prevCtx = app(CompanyContext::class);
                app()->instance(CompanyContext::class, new CompanyContext($m->company_id, $m->membership_id, $m->role_code, (string) $m->company_name, trim((string) $m->ruc)));
                Scope::flush();
                try {
                    $row = $fn($m);
                } finally {
                    app()->instance(CompanyContext::class, $prevCtx);
                    Scope::flush();
                }
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        } finally {
            DbContext::setCompany($active);
        }

        return $rows;
    }

    public function group(Request $request): JsonResponse
    {
        $current = (int) DB::selectOne("select extract(year from now() at time zone 'America/Lima')::int as y")->y;
        $year = (int) ($request->query('year') ?: $current);
        if ($year < 2000 || $year > $current) {
            throw ApiProblem::badRequest('Elige un año entre 2000 y el actual.');
        }
        $active = app(CompanyContext::class)->companyId;
        $group = DB::selectOne('select a.name, a.account_type from companies c join accounts a on a.id = c.account_id where c.id = ?', [$active]);
        $rows = $this->eachCompany(function (object $m) use ($year, $current, $active) {
            $svc = (new KpiService)->forAreas(Scope::areaMode() ? Scope::areaIds() : [])->forSites(Scope::siteIds());
            $kpis = array_values(array_map(fn ($k) => array_intersect_key($k, array_flip(['code', 'name', 'module', 'locked', 'value', 'label', 'basis', 'color', 'link'])),
                $svc->overview($year, null)));
            $alerts = $year === $current ? $svc->alerts() : [];

            return [
                'company_id' => $m->company_id, 'name' => $m->company_name, 'ruc' => trim($m->ruc), 'role' => $m->role_code, 'is_active' => $m->company_id === $active,
                'workers' => $svc->counts()['workers'], 'red' => count(array_filter($kpis, fn ($k) => ($k['color'] ?? null) === 'red')),
                'amber' => count(array_filter($kpis, fn ($k) => ($k['color'] ?? null) === 'amber')),
                'alerts' => array_sum(array_column($alerts, 'count')), 'alert_items' => $alerts, 'kpis' => $kpis,
            ];
        });
        // Orden por riesgo: más indicadores en rojo, luego más alertas, luego ámbar.
        usort($rows, fn ($a, $b) => [$b['red'], $b['alerts'], $b['amber']] <=> [$a['red'], $a['alerts'], $a['amber']]);

        // Columnas: los indicadores que tiene al menos una empresa, en el orden del tablero.
        $columns = [];
        foreach ($rows as $r) {
            foreach ($r['kpis'] as $k) {
                if (! $k['locked'] && ! isset($columns[$k['code']])) {
                    $columns[$k['code']] = ['code' => $k['code'], 'name' => $k['name']];
                }
            }
        }

        return response()->json(['data' => [
            'year' => $year,
            'group' => ['name' => $group?->name, 'type' => $group?->account_type],
            'columns' => array_values($columns),
            'companies' => $rows,
        ]]);
    }

    /**
     * GET /dsh/history?year=&site_id=&code=&population=   historia mensual de los indicadores (kpi_snapshots): valor acumulado del año al cierre de
     * cada mes, por sede (sin sede = toda la empresa). Con «.xlsx» (GET /dsh/history.xlsx) devuelve las series en Excel.
     */
    public function history(Request $request)
    {
        $year = (int) ($request->query('year') ?: date('Y'));
        $site = $request->query('site_id');
        $site = $site && Str::isUuid((string) $site) ? $site : null;
        $code = $request->query('code');
        // M-DSH: historia por área (además de por sede o de toda la empresa). Un jefe de área solo ve las suyas (RN-DSH-04).
        $area = $request->query('area_id');
        $area = $area && Str::isUuid((string) $area) ? $area : null;
        $mine = $this->leadAreas();
        if ($mine && (! $area || ! in_array($area, $mine, true))) {
            $area = $mine[0];
        }
        $population = in_array($request->query('population'), ['all', 'own', 'contractor'], true) ? (string) $request->query('population') : null;
        [$popSql, $popBind] = $area ? ['', []] : KpiService::snapshotPopulation($population);
        $rows = DB::select(
            "select distinct on (k.name, k.code, s.period_start) k.code, k.name, k.unit, k.formula_key, s.population, extract(month from s.period_start)::int as month, s.value, s.numerator, s.denominator, s.status_color, s.period_end,
                    s.status, s.reprocessed_at, s.reprocess_reason
               from kpi_snapshots s join kpi_definitions d on d.id = s.kpi_definition_id
               join kpi_definitions k on k.code = d.code and k.deleted_at is null and k.is_active and ".KpiService::EFFECTIVE."
              where s.deleted_at is null and extract(year from s.period_start) = ?".($area ? ' and s.area_id = ?::uuid' : ' and s.site_id is not distinct from ?::uuid and s.area_id is null').($code ? ' and k.code = ?' : '').$popSql.'
              order by k.name, k.code, s.period_start, s.computed_at desc', array_merge([$year, $area ?? $site], $code ? [$code] : [], $popBind));
        $series = [];
        foreach ($rows as $r) {
            $series[$r->code] ??= ['code' => $r->code, 'name' => $r->name, 'unit' => $r->unit, 'population' => $r->population, 'by_population' => KpiCatalog::byPopulation($r->formula_key), 'points' => []];
            $series[$r->code]['points'][] = ['month' => $r->month, 'value' => $r->value === null ? null : (float) $r->value, 'numerator' => $r->numerator, 'denominator' => $r->denominator,
                'color' => $r->status_color, 'as_of' => $r->period_end, 'status' => $r->status, 'reprocessed_at' => $r->reprocessed_at, 'reprocess_reason' => $r->reprocess_reason];
        }
        if (str_ends_with($request->path(), '.xlsx')) {
            $months = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Set', 'Oct', 'Nov', 'Dic'];
            $c = DB::selectOne('select legal_name, ruc from companies where id = ?', [app(\App\Core\Tenancy\CompanyContext::class)->companyId]);
            $sheet = [['INDICADORES SST '.$year.' (ACUMULADO DEL AÑO AL CIERRE DE CADA MES)'], ["{$c->legal_name} · RUC ".trim((string) $c->ruc)
                .($area ? ' · Área: '.DB::selectOne('select name from areas where id = ?', [$area])?->name : ($site ? ' · Sede: '.DB::selectOne('select name from sites where id = ?', [$site])?->name : ' · Toda la empresa'))], [], array_merge(['Indicador', 'Unidad'], $months)];
            foreach ($series as $s) {
                $byMonth = array_column($s['points'], 'value', 'month');
                $sheet[] = array_merge([$s['name'], $s['unit']], array_map(fn ($m) => $byMonth[$m] ?? null, range(1, 12)));
            }
            // De dónde sale cada valor: numerador, denominador y población (M-DSH §11).
            array_push($sheet, [], ['Detalle de cada valor'], ['Indicador', 'Mes', 'Valor', 'Numerador', 'Denominador', 'Población', 'Estado']);
            foreach ($series as $s) {
                foreach ($s['points'] as $p) {
                    $sheet[] = [$s['name'], $months[$p['month'] - 1], $p['value'], $p['numerator'] === null ? null : (float) $p['numerator'], $p['denominator'] === null ? null : (float) $p['denominator'],
                        ['all' => 'Toda la fuerza laboral', 'own' => 'Personal propio', 'contractor' => 'Contratistas'][$s['population']], $p['status'] === 'closed' ? 'Cerrado' : 'Provisional'];
                }
            }

            return response(\App\Core\Support\Xlsx::build('Indicadores', $sheet, 4), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"indicadores-{$year}.xlsx\"",
            ]);
        }

        return response()->json(['data' => ['year' => $year, 'site_id' => $site, 'area_id' => $area, 'series' => array_values($series),
            'can_reprocess' => in_array('dsh.kpi_snapshots.generate', \App\Core\Auth\Permissions::effective(), true),
            'areas' => DB::select("select a.id, a.name, s.name as site from areas a left join sites s on s.id = a.site_id where a.deleted_at is null".($mine ? " and a.id = any(?::uuid[])" : '')." order by s.name nulls last, a.name",
                $mine ? ['{'.implode(',', $mine).'}'] : [])]]);
    }

    /**
     * POST /dsh/history/reprocess {year, month, reason} — RN-DSH-06: vuelve a calcular un mes ya cerrado (por ejemplo, tras corregir
     * un registro de ese mes). Solo meses terminados; queda en la bitácora con el motivo y los valores antes y después.
     */
    public function reprocess(Request $request, \App\Modules\DSH\Services\KpiSnapshots $snapshots): JsonResponse
    {
        $d = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], ['reason.required' => 'Escribe el motivo del recálculo.', 'reason.min' => 'Explica el motivo en al menos 10 caracteres.']);
        $today = DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
        if (date('Y-m-t', strtotime(sprintf('%d-%02d-01', $d['year'], $d['month']))) >= $today) {
            throw ValidationException::withMessages(['month' => 'Ese mes aún no termina: se actualiza solo cada día.']);
        }
        $ctx = app(\App\Core\Tenancy\CompanyContext::class);
        $n = $snapshots->reprocess($ctx->companyId, (int) $d['year'], (int) $d['month'], trim($d['reason']), (string) $request->user()->id);

        return response()->json(['data' => ['rows' => $n]]);
    }

    /**
     * GET /dsh/boards — tableros de la empresa visibles para el rol (los de su rol y los generales), con sus indicadores en orden.
     * Los arma cada empresa con el editor (POST /dsh/boards); los de fábrica se crean al dar de alta la empresa.
     */
    public function boards(): JsonResponse
    {
        $role = app(\App\Core\Tenancy\CompanyContext::class)->roleCode;
        $edit = in_array('dsh.dashboards.update', \App\Core\Auth\Permissions::effective(), true);
        $boards = DB::select(
            'select id, name, audience_role, is_default, owner_user_id from dashboards where deleted_at is null'.($edit ? '' : ' and (audience_role is null or audience_role = ?)')
            .' order by is_default desc, name', $edit ? [] : [$role]);
        $available = KpiService::available();
        $codes = array_column($available, 'code');
        foreach ($boards as $b) {
            $w = DB::select(
                'select k.code, w.widget_type as type from dashboard_widgets w join kpi_definitions k on k.id = w.kpi_definition_id where w.dashboard_id = ? and w.deleted_at is null order by w.position, w.created_at', [$b->id]);
            // Un indicador desactivado o fuera del plan desaparece del tablero; su historia se conserva (ESC-DSH-03).
            $w = array_values(array_filter($w, fn ($x) => in_array($x->code, $codes, true)));
            $b->kpis = array_column($w, 'code');
            // M-DSH §5 widget_type: cada indicador del tablero se muestra como tarjeta, línea, barras o semáforo.
            $b->widgets = array_map(fn ($x) => ['code' => $x->code, 'type' => in_array($x->type, self::WIDGETS, true) ? $x->type : 'card'], $w);
            $b->mine = $b->audience_role === null || $b->audience_role === $role;
        }

        return response()->json(['data' => ['boards' => $boards, 'can_edit' => $edit, 'role' => $role,
            'kpis' => array_map(fn ($k) => ['code' => $k->code, 'name' => $k->name], $available)]]);
    }

    /** POST /dsh/boards {id?, name, audience_role?, kpi_codes[], widget_types{code: tipo}?} — editor de tableros: nombre, para qué rol y qué indicadores en qué orden. */
    public function saveBoard(Request $request): JsonResponse
    {
        if (! in_array('dsh.dashboards.update', \App\Core\Auth\Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no arma tableros.');
        }
        $d = $request->validate([
            'id' => ['nullable', 'uuid'], 'name' => ['required', 'string', 'max:120'], 'audience_role' => ['nullable', 'string', 'max:60'],
            'kpi_codes' => ['required', 'array', 'min:1', 'max:40'], 'kpi_codes.*' => ['string', 'max:80'],
            'widget_types' => ['nullable', 'array'], 'widget_types.*' => ['string', 'in:'.implode(',', self::WIDGETS)],
        ], ['name.required' => 'Escribe el nombre del tablero.', 'kpi_codes.required' => 'Elige al menos un indicador.', 'kpi_codes.min' => 'Elige al menos un indicador.']);
        $company = app(\App\Core\Tenancy\CompanyContext::class)->companyId;
        $uid = (string) auth()->id();
        $id = DB::transaction(function () use ($d, $company, $uid) {
            if (! empty($d['id'])) {
                if (! DB::update('update dashboards set name = ?, audience_role = ?, updated_by = ?, updated_at = now() where id = ? and deleted_at is null', [$d['name'], $d['audience_role'] ?? null, $uid, $d['id']])) {
                    throw ApiProblem::notFound('El tablero no existe.');
                }
                DB::update('update dashboard_widgets set deleted_at = now() where dashboard_id = ? and deleted_at is null', [$d['id']]);
                $id = $d['id'];
            } else {
                $id = DB::selectOne('insert into dashboards (company_id, name, audience_role, owner_user_id, is_default, created_by, updated_by) values (?, ?, ?, ?, false, ?, ?) returning id',
                    [$company, $d['name'], $d['audience_role'] ?? null, $uid, $uid, $uid])->id;
            }
            $available = array_column(KpiService::available(), null, 'code');
            foreach (array_values(array_unique($d['kpi_codes'])) as $pos => $code) {
                $k = $available[$code] ?? null;
                if ($k) {
                    DB::insert('insert into dashboard_widgets (company_id, dashboard_id, kpi_definition_id, widget_type, title, position, created_by, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?)',
                        [$company, $id, $k->id, $d['widget_types'][$code] ?? 'card', $k->name, $pos, $uid, $uid]);
                }
            }

            return $id;
        });

        return response()->json(['data' => ['id' => $id]], empty($d['id']) ? 201 : 200);
    }

    /** DELETE /dsh/boards/{id} — quita un tablero propio (los de fábrica no se borran). */
    public function deleteBoard(string $id): JsonResponse
    {
        if (! in_array('dsh.dashboards.delete', \App\Core\Auth\Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no quita tableros.');
        }
        if (! Str::isUuid($id) || ! DB::update('update dashboards set deleted_at = now() where id = ? and not is_default and deleted_at is null', [$id])) {
            throw ApiProblem::notFound('El tablero no existe o es de fábrica.');
        }

        return response()->json(['data' => ['id' => $id]]);
    }
}
