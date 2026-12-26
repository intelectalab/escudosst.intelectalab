<?php

namespace App\Modules\PSI;

use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

/** Periodicidad del monitoreo psicosocial (P-82, RN-PSI-06). Mientras el especialista no la defina, no se calcula ningún vencimiento. */
final class PsychosocialMonitoring
{
    public const ACTIVITY = 'Monitoreo de factores de riesgo psicosocial';

    /** @return array{months: ?int, last: ?string, due: ?string} */
    public static function status(): array
    {
        $months = (int) LegalParams::number('psychosocial.monitoring_months', 0);
        $last = DB::selectOne("select max(coalesce(reported_on, ends_on)) as d from psychosocial_surveys where status = 'reported' and deleted_at is null")?->d;
        $due = $months > 0 && $last ? DB::selectOne('select (?::date + make_interval(months => ?::int))::date as d', [$last, $months])->d : null;

        return ['months' => $months > 0 ? $months : null, 'last' => $last, 'due' => $due];
    }

    /** Al vencer el plazo, la actividad aparece en el programa anual del año (una sola vez). */
    public static function schedule(string $due): void
    {
        $month = max($due, now('America/Lima')->toDateString());
        DB::insert(
            "insert into program_activities (company_id, program_id, title, description, activity_type, linked_module, planned_months, frequency, goal_quantity, status)
             select p.company_id, p.id, ?, 'Se agregó sola al cumplirse el plazo del monitoreo periódico.', 'monitoring', 'PSI', array[?]::smallint[], null, 1, 'planned'
               from annual_programs p where p.deleted_at is null and p.status in ('approved', 'in_execution') and p.year = ?
                and not exists (select 1 from program_activities a where a.program_id = p.id and a.linked_module = 'PSI' and a.activity_type = 'monitoring' and a.status <> 'cancelled' and a.deleted_at is null)",
            [self::ACTIVITY, (int) substr($month, 5, 2), (int) substr($month, 0, 4)]);
    }
}
