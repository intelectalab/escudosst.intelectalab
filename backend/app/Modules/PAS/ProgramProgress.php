<?php

declare(strict_types=1);

namespace App\Modules\PAS;

use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

/**
 * RN-PAS-01: % de avance = actividades-mes ejecutadas (validadas) / actividades-mes programadas hasta la fecha de corte;
 * «parcial» vale el factor partial_execution_weight. Una sola fórmula para la pantalla, el programa y el tablero.
 */
final class ProgramProgress
{
    /** Celdas actividad × mes programado con su valor (1, el peso de parcial o 0). @return list<object> */
    public static function cells(string $programId): array
    {
        return DB::select(
            "select a.id, m.month, coalesce(u.full_name, 'Sin responsable') as responsible, coalesce(ar.name, 'Sin área') as area,
                    coalesce(max(case when x.status = 'partial' then ?::numeric else 1 end) filter (where x.id is not null), 0) as value
               from program_activities a cross join lateral unnest(a.planned_months) as m(month)
               left join users u on u.id = a.responsible_user_id
               left join areas ar on ar.id = a.area_id
               left join activity_executions x on x.activity_id = a.id and x.deleted_at is null and x.verified_at is not null
                    and coalesce(x.planned_month, extract(month from x.executed_on)::int) = m.month
              where a.program_id = ? and a.deleted_at is null and a.status <> 'cancelled'
              group by a.id, m.month, u.full_name, ar.name", [self::weight(), $programId]);
    }

    public static function weight(): float
    {
        return (float) LegalParams::number('partial_execution_weight', 0.5);
    }

    /** Mes de corte: el actual en el año en curso, 12 si el año ya pasó y 0 si aún no empieza. */
    public static function cutMonth(int $year): int
    {
        $now = now('America/Lima');

        return $year < (int) $now->format('Y') ? 12 : ($year > (int) $now->format('Y') ? 0 : (int) $now->format('n'));
    }

    /** @return array{planned: int, executed: float, pct: ?float} */
    public static function total(string $programId, int $year): array
    {
        $cut = self::cutMonth($year);
        $due = array_filter(self::cells($programId), fn ($x) => (int) $x->month <= $cut);
        $planned = count($due);
        $done = round(array_sum(array_map(fn ($x) => (float) $x->value, $due)), 2);

        return ['planned' => $planned, 'executed' => $done, 'pct' => $planned ? round($done * 100 / $planned, 2) : null];
    }

    /** Programa que rige el año: el aprobado o en ejecución primero, y su última versión. */
    public static function programFor(int $year): ?object
    {
        return DB::selectOne("select id, year, title from annual_programs where deleted_at is null and year = ?
                               order by (status in ('approved', 'in_execution')) desc, version_number desc limit 1", [$year]);
    }

    /** Guarda en annual_programs.progress_pct el avance de RN-PAS-01. */
    public static function store(string $programId): void
    {
        $p = DB::selectOne('select id, year from annual_programs where id = ?', [$programId]);
        if ($p) {
            DB::update('update annual_programs set progress_pct = ? where id = ?', [self::total($p->id, (int) $p->year)['pct'] ?? 0, $p->id]);
        }
    }
}
