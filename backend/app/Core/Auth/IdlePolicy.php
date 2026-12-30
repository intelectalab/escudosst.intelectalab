<?php

namespace App\Core\Auth;

use App\Core\Support\CompanySettings;
use App\Core\Tenancy\DbContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Minutos de inactividad tras los que se cierra la sesión (decisión del 15/12/2026): cada empresa los ajusta en
 * Mi empresa › Configuración (general y roles médicos, 5 a 120). Sin ajuste rige el general que puso el
 * Dueño en Panel › Catálogos globales › Parámetros legales y, si no puso ninguno, el del servidor (escudo.auth.idle_minutes
 * y idle_minutes_medical). Si la persona está en varias empresas rige el más estricto; el de
 * roles médicos solo cuenta en las empresas donde tiene rol médico. Se recalcula como mucho una vez por minuto.
 */
final class IdlePolicy
{
    /** El menor valor que permite el ajuste: antes de esos minutos no hace falta consultar nada. */
    public const MIN = 5;

    public static function minutesFor(string $userId): int
    {
        return Cache::remember("idle-policy:{$userId}", 60, function () use ($userId) {
            $general = (int) CompanySettings::platformValue('idle_minutes');
            $medical = (int) CompanySettings::platformValue('idle_minutes_medical');
            // La empresa y el usuario de la conexión se dejan como estaban al terminar (con conexiones persistentes no
            // sobreviven a esta consulta).
            $prevUser = DbContext::userId();
            $prev = DbContext::companyId();
            DbContext::setUser($userId);
            $rows = DB::select("select distinct m.company_id,
                    bool_or(m.role_code in ('occupational_doctor', 'health_staff')
                        or m.role_code in (select code from roles where base_role_code in ('occupational_doctor', 'health_staff'))) over (partition by m.company_id) as medical
                  from app_my_memberships() m");
            $limits = [];
            try {
                foreach ($rows as $r) {
                    DbContext::setCompany($r->company_id, false);
                    $g = CompanySettings::value('idle_minutes', $r->company_id) ?? $general;
                    $limits[] = $g;
                    if ($r->medical) {
                        $limits[] = CompanySettings::value('idle_minutes_medical', $r->company_id) ?? $medical;
                    }
                }
            } finally {
                DbContext::setCompany($prev, false);
                DbContext::setUser($prevUser);
            }
            $limits = array_filter($limits ?: [$general], fn ($x) => $x > 0);

            return $limits ? (int) min($limits) : 0;
        });
    }
}
