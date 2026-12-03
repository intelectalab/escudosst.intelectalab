<?php

namespace App\Modules\PAS;

use App\Core\Support\CompanySettings;
use App\Modules\ACR\AutoAction;
use Illuminate\Database\ConnectionInterface;

/**
 * M-PAS §12 («acciones por actividades vencidas en ACR si se configura»): si la empresa activó pas_overdue_creates_action,
 * cada actividad del programa aprobado que cerró el mes anterior sin ejecución genera una acción correctiva para su
 * responsable, una sola vez por actividad y mes. La acción vence el último día del mes en curso (el mes en que se debe
 * recuperar). Sin el ajuste, la actividad vencida solo se avisa (SstAlerts «pas.activity_overdue»).
 */
final class OverdueActions
{
    public static function daily(ConnectionInterface $db, string $company): int
    {
        if (CompanySettings::value('pas_overdue_creates_action', $company) !== true) {
            return 0;
        }
        $month = $db->selectOne("select to_char(current_date - interval '1 month', 'MM/YYYY') as m")->m;
        $due = $db->selectOne("select (date_trunc('month', current_date) + interval '1 month - 1 day')::date as d")->d;
        $rows = $db->select(
            "select a.id, a.title, a.responsible_user_id, p.title as program
               from program_activities a join annual_programs p on p.id = a.program_id and p.deleted_at is null and p.status in ('approved', 'in_execution')
              where a.deleted_at is null and a.status in ('planned', 'in_progress', 'overdue') and a.responsible_user_id is not null
                and p.year = extract(year from current_date - interval '1 month')
                and extract(month from current_date - interval '1 month')::int2 = any(a.planned_months)
                and not exists (select 1 from activity_executions x where x.activity_id = a.id and x.deleted_at is null
                                  and date_trunc('month', x.executed_on) = date_trunc('month', current_date - interval '1 month'))"
        );
        $n = 0;
        foreach ($rows as $r) {
            $title = mb_substr("Actividad vencida del PASST ({$month}): {$r->title}", 0, 300);
            if ($db->selectOne("select 1 as ok from corrective_actions where source_type = 'other' and source_id = ? and title = ? and deleted_at is null", [$r->id, $title])) {
                continue;
            }
            AutoAction::create($company, 'other', $r->id, $title,
                "La actividad «{$r->title}» del programa «{$r->program}» no se ejecutó en {$month}. Ejecútala o reprográmala con su motivo.",
                $r->responsible_user_id, $due);
            $n++;
        }

        return $n;
    }
}
