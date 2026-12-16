<?php

namespace App\Modules\DSH\Services;

use App\Core\Tenancy\DbContext;
use Illuminate\Support\Facades\DB;

/**
 * M-DSH: guarda cada día el valor de los indicadores de cada empresa (kpi_snapshots) para ver su historia por mes y sede.
 * Cada fila es el valor acumulado del año al cierre del mes (o a hoy en el mes en curso), igual que el tablero; una fila por
 * indicador, mes y ámbito: toda la empresa, cada sede y cada área (con sus subáreas). Al correr por primera vez completa los meses ya pasados del año.
 */
final class KpiSnapshots
{
    public function __construct(private KpiService $kpis) {}

    public function run(): int
    {
        $companies = DB::connection('platform')->select(
            "select c.id from companies c join subscriptions s on s.company_id = c.id
              where c.deleted_at is null and c.status = 'active' and s.deleted_at is null and s.status in ('trialing','active','past_due','grace')");
        $n = 0;
        foreach ($companies as $c) {
            $n += $this->forCompany($c->id);
        }

        return $n;
    }

    public function forCompany(string $company): int
    {
        $n = $this->snapshots($company);
        try {
            DB::transaction(function () use ($company) {
                DbContext::setCompany($company);
                \App\Modules\REC\Rules\DocsFieldRules::refreshKpiTargets();
            });
        } catch (\Throwable $e) {
            report($e);
        }

        return $n;
    }

    /**
     * RN-DSH-06: reproceso explícito de un mes cerrado (lo pide alguien con dsh.kpi_snapshots.generate, con motivo). Vuelve a
     * calcular el mes en todos sus ámbitos y deja el cambio en la bitácora con el valor anterior de cada indicador de la empresa.
     */
    public function reprocess(string $company, int $year, int $month, string $reason, string $actorUserId): int
    {
        $start = sprintf('%d-%02d-01', $year, $month);
        $before = DB::select('select k.code, s.value from kpi_snapshots s join kpi_definitions k on k.id = s.kpi_definition_id
                               where s.period_start = ? and s.site_id is null and s.area_id is null and s.deleted_at is null order by k.code', [$start]);
        $n = $this->snapshots($company, [$year, $month], $reason);
        $after = DB::select('select k.code, s.value from kpi_snapshots s join kpi_definitions k on k.id = s.kpi_definition_id
                              where s.period_start = ? and s.site_id is null and s.area_id is null and s.deleted_at is null order by k.code', [$start]);
        $role = app()->bound(\App\Core\Tenancy\CompanyContext::class) ? app(\App\Core\Tenancy\CompanyContext::class)->roleCode : null;
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, reason)
                    values (?, ?, ?, 'user', 'kpi_month_reprocessed', 'DSH', 'kpi_snapshots', null, ?::jsonb, ?)",
            [$company, $actorUserId, $role, json_encode(['month' => substr($start, 0, 7), 'rows' => $n,
                'before' => array_column($before, 'value', 'code'), 'after' => array_column($after, 'value', 'code')], JSON_UNESCAPED_UNICODE), $reason]);

        return $n;
    }

    /** @param array{0:int,1:int}|null $only  un mes cerrado a reprocesar (año, mes); null = corrida diaria */
    private function snapshots(string $company, ?array $only = null, ?string $reason = null): int
    {
        return DB::transaction(function () use ($company, $only, $reason) {
            DbContext::setCompany($company);
            if (! DB::selectOne("select 1 as ok from feature_flags where module_code = 'DSH' and mode in ('enabled', 'read_only') and deleted_at is null")) {
                return 0;
            }
            $today = DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
            // Ámbitos: toda la empresa (sede vacía), cada sede y cada área activa (con sus subáreas; M-DSH §5 kpi_snapshots.area_id).
            $scopes = array_map(fn ($s) => [$s, null], array_merge([null], array_column(DB::select("select id from sites where deleted_at is null and status = 'active'"), 'id')));
            foreach (DB::select("select id, site_id from areas where deleted_at is null and coalesce(status, 'active') = 'active'") as $a) {
                $scopes[] = [$a->site_id, $a->id];
            }
            $defs = collect(DB::select('select id, code from kpi_definitions where deleted_at is null and is_active
                and (company_id is not null or not exists (select 1 from kpi_definitions o where o.company_id is not null and o.code = kpi_definitions.code and o.deleted_at is null))'))->keyBy('code');
            // Meses a calcular: los del año en curso hasta hoy, más los meses anteriores que quedaron provisionales (por ejemplo
            // diciembre, si el último cálculo del año no llegó al 31). Con $only, solo ese mes.
            $periods = [];
            if ($only) {
                $periods[] = sprintf('%d-%02d-01', $only[0], $only[1]);
            } else {
                $year = (int) substr($today, 0, 4);
                for ($m = 1; $m <= (int) substr($today, 5, 2); $m++) {
                    $periods[] = sprintf('%d-%02d-01', $year, $m);
                }
                foreach (DB::select("select distinct period_start::text as p from kpi_snapshots where status = 'provisional' and period_start < ? and deleted_at is null", [$year.'-01-01']) as $r) {
                    $periods[] = $r->p;
                }
            }
            $n = 0;
            foreach ($periods as $start) {
                $year = (int) substr($start, 0, 4);
                $end = date('Y-m-t', strtotime($start));
                $open = $end >= $today;
                $asOf = min($end, $today);
                foreach ($scopes as [$site, $area]) {
                    // RN-DSH-06: un mes cerrado no se recalcula salvo reproceso explícito; el mes en curso se actualiza cada día.
                    if (! $only && ! $open && DB::selectOne("select 1 as ok from kpi_snapshots where period_start = ? and site_id is not distinct from ?::uuid and area_id is not distinct from ?::uuid
                                                              and status = 'closed' and deleted_at is null limit 1", [$start, $site, $area])) {
                        continue;
                    }
                    $calc = clone $this->kpis;
                    if ($area) {
                        $calc->forAreas(array_column(DB::select(
                            'with recursive t as (select id from areas where id = ? union all select a.id from areas a join t on a.parent_area_id = t.id where a.deleted_at is null) select id from t', [$area]), 'id'));
                    }
                    foreach ($calc->overview($year, $area ? null : $site, $asOf) as $k) {
                        if (! empty($k['locked']) || ! isset($defs[$k['code']]) || ($area && ($k['value'] ?? null) === null)) {
                            continue;
                        }
                        $status = $open ? 'provisional' : 'closed';
                        $vals = [$asOf, $k['value'], $k['numerator'] ?? null, $k['denominator'] ?? null, $k['color'] ?? null,
                            json_encode(['label' => $k['label'] ?? null, 'basis' => $k['basis'] ?? null], JSON_UNESCAPED_UNICODE), $status];
                        $upd = DB::update(
                            "update kpi_snapshots set period_end = ?, value = ?, numerator = ?, denominator = ?, status_color = ?, details = ?::jsonb, status = ?,
                                    closed_at = case when ? = 'closed' then coalesce(closed_at, now()) end,
                                    reprocessed_at = case when ? then now() else reprocessed_at end, reprocess_reason = case when ? then ? else reprocess_reason end,
                                    computed_at = now(), updated_at = now()
                              where kpi_definition_id = ? and period_start = ? and site_id is not distinct from ?::uuid and area_id is not distinct from ?::uuid and deleted_at is null",
                            [...$vals, $status, (bool) $only, (bool) $only, $reason, $defs[$k['code']]->id, $start, $site, $area]);
                        if (! $upd) {
                            DB::insert(
                                "insert into kpi_snapshots (company_id, kpi_definition_id, period_start, site_id, area_id, period_end, value, numerator, denominator, status_color, details, status,
                                                            closed_at, reprocessed_at, reprocess_reason, computed_at)
                                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, case when ? = 'closed' then now() end, case when ? then now() end, ?, now())",
                                [$company, $defs[$k['code']]->id, $start, $site, $area, ...$vals, $status, (bool) $only, $reason]);
                        }
                        $n++;
                    }
                }
            }

            return $n;
        });
    }
}
