<?php

namespace App\Modules\PSI;

use App\Core\Auth\Scope;
use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

/**
 * Descanso sentado y alternancia de postura (Ley 32721; RN-PSI-08 y RN-PSI-09): esquema de asientos declarado por puesto, su
 * verificación con una inspección «standing_rest» y el estado de cada puesto. Los plazos y el umbral son parámetros por confirmar.
 */
final class StandingRest
{
    public const METHOD = 'standing_rest_32721';

    public const TELEWORK = 'self_assessment_telework';

    /** Estos métodos no miden riesgo ergonómico: no cuentan como evaluación del puesto. */
    public const NOT_ERGONOMIC = "('standing_rest_32721', 'self_assessment_telework')";

    public const TEMPLATE = 'INS-SIL';

    public const CLAUSE = 'Descanso sentado y alternancia de postura (Ley 32721)';

    public static function hours(): float
    {
        return LegalParams::number('chair.prolonged_standing_hours', 3);
    }

    /** Fecha límite de adecuación: vigencia de la ley más el plazo P-77; null si falta alguno de los dos datos. */
    public static function deadline(): ?string
    {
        $on = DB::selectOne("select effective_on from legal_norms where company_id is null and norm_type = 'law' and number = '32721' and deleted_at is null")?->effective_on;
        $days = (int) LegalParams::number('chair.company_adaptation_days', 0);

        return $on && $days > 0 ? date('Y-m-d', strtotime("{$on} +{$days} days")) : null;
    }

    /** Secciones que debe tener el RISST: las mínimas del art. 74 y, mientras P-76 lo pida, la de descanso sentado. @return list<string> */
    public static function risstSections(): array
    {
        $list = LegalParams::list('ris_risst_sections');
        if (self::clauseRequired() && ! in_array(self::CLAUSE, $list, true)) {
            $list[] = self::CLAUSE;
        }

        return $list;
    }

    public static function clauseRequired(): bool
    {
        return LegalParams::flag('chair.risst_clause_required', true);
    }

    /** El reglamento vigente ya incluye la cláusula; null si no hay reglamento vigente. */
    public static function clausePresent(): ?bool
    {
        $v = DB::selectOne("select content_outline from risst_versions where status = 'effective' and deleted_at is null limit 1");
        if (! $v) {
            return null;
        }
        $o = $v->content_outline;
        for ($i = 0; $i < 2 && is_string($o); $i++) {
            $o = json_decode($o, true);
        }

        return in_array(self::CLAUSE, is_array($o) ? $o : [], true);
    }

    /**
     * Puestos activos con su última declaración y su última verificación.
     * state: undeclared, not_applicable, exempt, unverified, compliant o non_compliant (hallazgo de la verificación sin cerrar).
     *
     * @return list<object>
     */
    public static function positions(): array
    {
        $rows = DB::select(
            "select p.id, p.name, a.name as area, a.site_id, s.name as site,
                    (select count(*) from workers w where w.current_position_id = p.id and w.status = 'active' and w.deleted_at is null) as workers,
                    e.id as assessment_id, e.assessed_on, e.checklist, i.id as inspection_id, i.code as inspection_code, i.status as inspection_status,
                    (i.completed_at at time zone 'America/Lima')::date as inspected_on, i.scheduled_on,
                    (select count(*) from findings f join inspections x on x.id = f.inspection_id and x.deleted_at is null left join corrective_actions c on c.id = f.corrective_action_id
                      where x.position_id = p.id and x.inspection_type = 'standing_rest' and f.deleted_at is null and f.status in ('open', 'action_assigned')
                        and coalesce(c.status, 'open') not in ('verified', 'closed')) as open_findings
               from positions p left join areas a on a.id = p.area_id left join sites s on s.id = a.site_id
               left join lateral (select id, assessed_on, checklist from ergonomic_assessments x where x.position_id = p.id and x.method = ? and x.deleted_at is null
                                   order by x.assessed_on desc, x.created_at desc limit 1) e on true
               left join lateral (select id, code, status, completed_at, scheduled_on from inspections x where x.position_id = p.id and x.inspection_type = 'standing_rest' and x.deleted_at is null
                                     and x.status <> 'cancelled' order by coalesce(x.completed_at, x.scheduled_on::timestamptz, x.created_at) desc limit 1) i on true
              where p.deleted_at is null and p.status = 'active'".Scope::andTable('positions', 'p').' order by p.name', [self::METHOD]);
        foreach ($rows as $r) {
            $r->workers = (int) $r->workers;
            $r->open_findings = (int) $r->open_findings;
            $r->scheme = $r->checklist ? json_decode((string) $r->checklist, true) : null;
            unset($r->checklist);
            $mode = $r->scheme['mode'] ?? null;
            $r->state = match (true) {
                $r->open_findings > 0 => 'non_compliant',
                ! $r->assessment_id => 'undeclared',
                $mode === null => 'not_applicable',
                $mode === 'exempt' => 'exempt',
                $r->inspected_on === null => 'unverified',
                default => 'compliant',
            };
        }

        return $rows;
    }

    /**
     * Lo que muestra en rojo o ámbar el inicio de quien dirige la seguridad: puestos con la verificación observada y la cláusula del
     * reglamento que falta. $psi y $ris: módulos activos y visibles para el rol. @return list<array<string, mixed>>
     */
    public static function gaps(bool $psi, bool $ris): array
    {
        $out = [];
        if ($psi) {
            $bad = array_values(array_filter(self::positions(), fn ($p) => $p->state === 'non_compliant'));
            if ($bad) {
                $out[] = ['key' => 'chair_findings', 'tone' => 'red', 'title' => count($bad) === 1 ? '1 puesto no cumple el descanso sentado' : count($bad).' puestos no cumplen el descanso sentado',
                    'detail' => implode(', ', array_slice(array_column($bad, 'name'), 0, 3)).(count($bad) > 3 ? '…' : '').'. Se corrige al cerrar los hallazgos de la verificación.',
                    'reference' => 'Ley 32721', 'href' => '/m/psi#descanso-sentado'];
            }
        }
        $deadline = self::deadline();
        if ($ris && $deadline && self::clauseRequired() && self::clausePresent() === false) {
            $today = now('America/Lima')->toDateString();
            $near = date('Y-m-d', strtotime("{$deadline} -".(int) LegalParams::number('chair.adaptation_notice_days', 30).' days'));
            if ($today >= $near) {
                $late = $today > $deadline;
                $out[] = ['key' => 'risst_clause', 'tone' => $late ? 'red' : 'amber', 'title' => $late ? 'Al reglamento interno le falta la cláusula de descanso sentado' : 'Agrega la cláusula de descanso sentado al reglamento interno',
                    'detail' => ($late ? 'El plazo de adecuación venció el ' : 'El plazo de adecuación vence el ').date('d/m/Y', strtotime($deadline)).'.', 'reference' => 'Ley 32721', 'href' => '/m/ris'];
            }
        }

        return $out;
    }
}
