<?php

namespace App\Modules\EST;

use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * RN-EST-07 y RN-ACC-09: a quién cuentan los índices. Los accidentes y las horas-hombre salen siempre de la misma población:
 * solo personal propio, o propio y contratistas cuando la empresa activa include_contractors_in_stats.
 * Lo usan el tablero (KpiService), Estadísticas y el ajuste de meses cerrados, para que todos den el mismo número.
 */
final class StatsPopulation
{
    public static function includesContractors(): bool
    {
        // En las tareas programadas no hay CompanyContext: la empresa activa es la de la sesión de la base (DbContext::setCompany).
        $company = app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId : null;
        $v = DB::selectOne(
            "select value from legal_parameters where key = 'include_contractors_in_stats' and (company_id is null or company_id = coalesce(?::uuid, nullif(current_setting('app.company_id', true), '')::uuid)) and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by company_id nulls last, valid_from desc limit 1",
            [$company]
        );

        return filter_var($v->value ?? null, FILTER_VALIDATE_BOOLEAN);
    }

    /** Condición sobre sst_events: sin contratistas, deja fuera los eventos de contratista. */
    public static function eventsSql(bool $withContractors): string
    {
        return $withContractors ? '' : ' and not (is_contractor_event or contractor_id is not null)';
    }

    /** Suma de horas-hombre de man_hours de la misma población. */
    public static function hoursSql(bool $withContractors): string
    {
        return $withContractors ? 'sum(hours_worked + coalesce(contractor_hours, 0))' : 'sum(hours_worked)';
    }

    /** Suma de trabajadores de man_hours de la misma población. */
    public static function workersSql(bool $withContractors): string
    {
        return $withContractors ? 'sum(worker_count + coalesce(contractor_worker_count, 0))' : 'sum(worker_count)';
    }
}
