<?php

namespace App\Modules\DSH\Services\Formulas;

use App\Core\Support\LegalParams;
use App\Modules\PAS\ProgramProgress;
use App\Modules\REG\RegistersController;
use Illuminate\Support\Facades\DB;

/** ESC-DSH-T02: indicadores que exige la R.M. 050-2013-TR y los que revisa una fiscalización. Los usa KpiService. */
trait MandatoryFormulas
{
    private function mandatory(string $key): ?array
    {
        $year = (int) substr($this->from, 0, 4);

        return match ($key) {
            'incidence_rate_diseases' => $this->diseaseRate(),
            'fatal_accidents_count' => $this->eventCount("event_type = 'fatal_accident'", 'accidentes mortales en el año'),
            'disabling_accidents_count' => $this->eventCount("event_type = 'disabling_accident'", 'accidentes incapacitantes en el año'),
            'dangerous_incidents_count' => $this->eventCount("event_type = 'dangerous_incident'", 'incidentes peligrosos en el año'),
            'lost_days_count' => $this->count(
                "select coalesce(sum(lost_days), 0) as num, null as den from sst_events where deleted_at is null and status <> 'discarded'
                    and event_type in ('fatal_accident', 'disabling_accident', 'minor_accident') and {$this->day('occurred_at')} between ? and ?".$this->eventsPop().$this->siteSql('site_id'),
                [$this->from, $this->to], 'días perdidos por accidentes en el año'),
            'man_hours_registered' => $this->registeredHours(),
            'statistics_closed_on_time_pct' => $this->closedOnTime($year),
            'iperc_coverage_pct' => $this->ratio(
                "select count(*) filter (where exists (
                            select 1 from iperc_matrices m join iperc_versions v on v.id = m.current_version_id and v.deleted_at is null
                             where m.deleted_at is null and m.status in ('active', 'review_required') and (m.next_review_on is null or m.next_review_on >= ?::date)
                               and (m.position_id = p.id or exists (select 1 from iperc_rows r where r.iperc_version_id = v.id and r.position_id = p.id and r.deleted_at is null)))) as num,
                        count(*) as den
                   from positions p left join areas a on a.id = p.area_id where p.deleted_at is null and p.status = 'active'".$this->siteSql('a.site_id').$this->areaSql('p.area_id'),
                [$this->today], 'puestos con IPERC vigente'),
            'iperc_critical_uncontrolled_count' => $this->count(
                "select count(*) filter (where not exists (select 1 from iperc_controls c where c.iperc_row_id = r.id and c.deleted_at is null and c.status in ('implemented', 'verified'))) as num,
                        count(*) as den
                   from iperc_matrices m join iperc_rows r on r.iperc_version_id = m.current_version_id and r.deleted_at is null
                  where m.deleted_at is null and m.status <> 'archived' and r.risk_level in ('intolerable', 'critical')".$this->siteSql('m.site_id').$this->areaSql('m.area_id'), [],
                'riesgos intolerables o críticos sin control implementado'),
            'iperc_review_overdue_pct' => $this->ratio(
                "select count(*) filter (where next_review_on < ?) as num, count(*) as den from iperc_matrices where deleted_at is null and status <> 'archived'"
                    .$this->siteSql('site_id').$this->areaSql('area_id'), [$this->today], 'matrices IPERC con la revisión vencida'),
            'investigations_on_time_pct' => $this->ratio(
                "select count(*) filter (where i.status in ('approved', 'closed') and {$this->day('i.approved_at')} <= i.due_on) as num, count(*) as den
                   from investigations i join sst_events e on e.id = i.event_id
                  where i.deleted_at is null and e.deleted_at is null and e.status <> 'discarded' and i.due_on between ? and ?"
                    .$this->eventsPop('e.', false).$this->siteSql('e.site_id').$this->areaSql('e.area_id'), [$this->from, $this->to], 'investigaciones aprobadas dentro de su plazo'),
            'investigation_root_cause_actions_pct' => $this->ratio(
                "select count(distinct e.id) filter (where exists (select 1 from investigation_causes c join corrective_actions a on a.id = c.corrective_action_id and a.deleted_at is null and a.status <> 'cancelled'
                                                                    where c.investigation_id = i.id and c.deleted_at is null and c.cause_level in ('basic', 'root', 'lack_of_control'))) as num,
                        count(distinct e.id) as den
                   from investigations i join sst_events e on e.id = i.event_id
                  where i.deleted_at is null and e.deleted_at is null and e.status <> 'discarded' and e.event_type in ('fatal_accident', 'disabling_accident', 'minor_accident')
                    and {$this->day('e.occurred_at')} between ? and ?".$this->eventsPop('e.', false).$this->siteSql('e.site_id').$this->areaSql('e.area_id'), [$this->from, $this->to],
                'accidentes investigados con acción correctiva desde su causa básica'),
            'audit_program_compliance_pct' => $this->ratio(
                "select count(*) filter (where status in ('report_pending', 'closed')) as num, count(*) as den from audits
                  where deleted_at is null and status <> 'cancelled' and starts_on between ? and ?".$this->siteSql('site_id', true), [$this->from, $this->to],
                'auditorías ejecutadas de las programadas a la fecha'),
            'audit_findings_closed_pct' => $this->ratio(
                "select count(*) filter (where coalesce({$this->day('c.completed_at')}, case when f.status = 'resolved' then {$this->day('f.updated_at')} end) <= f.due_on) as num, count(*) as den
                   from audit_findings f join audits a on a.id = f.audit_id and a.deleted_at is null left join corrective_actions c on c.id = f.corrective_action_id and c.deleted_at is null and c.status <> 'cancelled'
                  where f.deleted_at is null and f.status <> 'dismissed' and f.due_on between ? and ?".$this->siteSql('a.site_id', true), [$this->from, $this->to],
                'hallazgos de auditoría resueltos dentro de su plazo'),
            'committee_meetings_held_pct' => $this->committeePeriods('committee_ordinary_meeting_months', ['committee', 'subcommittee'],
                fn (object $c, string $a, string $b) => (bool) DB::selectOne(
                    "select 1 as ok from committee_meetings where committee_id = ? and deleted_at is null and meeting_type = 'ordinary' and status in ('held', 'minutes_draft', 'minutes_signed')
                        and {$this->day('coalesce(held_at, scheduled_at)')} between ? and ? limit 1", [$c->id, $a, $b]),
                'reuniones ordinarias del comité realizadas de las exigidas'),
            'committee_inspections_done_pct' => $this->committeePeriods('committee_inspection_frequency_months', ['committee', 'subcommittee', 'supervisor'],
                fn (object $c, string $a, string $b) => (bool) DB::selectOne(
                    "select 1 as ok from inspections where deleted_at is null and committee_participation and status in ('completed', 'signed', 'closed')
                        and coalesce({$this->day('completed_at')}, scheduled_on) between ? and ?".($c->site_id ? ' and site_id = ?' : '').' limit 1', $c->site_id ? [$a, $b, $c->site_id] : [$a, $b]),
                'periodos con inspección del comité de los exigidos'),
            'committee_agreements_done_pct' => $this->ratio(
                "select count(*) filter (where g.status = 'fulfilled') as num, count(*) as den from meeting_agreements g join committee_meetings m on m.id = g.meeting_id and m.deleted_at is null
                   join committees c on c.id = m.committee_id where g.deleted_at is null and g.status <> 'cancelled' and g.due_on between ? and ?".$this->siteSql('c.site_id', true),
                [$this->from, $this->to], 'acuerdos del comité cumplidos de los que ya debían cumplirse'),
            // Igual que el autodiagnóstico de SUN: versión formal del registro generada en el año.
            'registers_up_to_date_pct' => $this->share((float) DB::selectOne(
                "select count(distinct register_type) as n from register_exports where deleted_at is null and status in ('generated', 'pending_signature', 'signed')
                    and register_type = any(?::text[]) and {$this->day('coalesce(generated_at, created_at)')} between ? and ?",
                ['{'.implode(',', array_keys(RegistersController::TYPES)).'}', $this->from, $this->to])->n, count(RegistersController::TYPES), 'registros obligatorios generados en el año'),
            // Cargos pedidos en una campaña o recordatorio; el plazo es ack_campaign_check_days desde que se pidió.
            'documents_acknowledged_pct' => $this->ratio(
                "select count(*) filter (where {$this->day('a.acknowledged_at')} <= n.asked + ?::int) as num, count(*) as den from (
                    select x.subject_id, x.recipient_worker_id, min({$this->day('x.created_at')}) as asked from notifications x
                     where x.event_code = 'doc.ack_requested' and x.deleted_at is null and x.recipient_worker_id is not null group by 1, 2) n
                   join workers w on w.id = n.recipient_worker_id and w.deleted_at is null
                   left join document_acknowledgements a on a.document_version_id = n.subject_id and a.worker_id = n.recipient_worker_id
                  where n.asked >= ? and n.asked + ?::int <= ?::date".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id'),
                [$d = (int) LegalParams::number('ack_campaign_check_days', 7), $this->from, $d, $this->to], 'cargos de documentos firmados dentro del plazo'),
            'sunafil_requirements_closed_pct' => $this->ratio(
                "select count(*) filter (where status in ('ready', 'generated', 'shared', 'closed') and built_at <= appearance_at) as num, count(*) as den from inspection_dossiers
                  where deleted_at is null and {$this->day('appearance_at')} between ? and ?".$this->siteSql('site_id', true), [$this->from, $this->to],
                'expedientes de SUNAFIL listos antes de la comparecencia'),
            'objectives_progress_pct' => $this->objectivesProgress($year),
            'annual_plan_progress_pct' => $this->planProgress($year),
            'management_review_done_pct' => $this->share((float) (bool) DB::selectOne(
                "select 1 as ok from management_reviews where deleted_at is null and year = ? and status in ('completed', 'closed') and coalesce(review_on, ?::date) <= ?::date limit 1", [$year, $this->to, $this->to]),
                1, 'revisión por la dirección completada en el año'),
            default => null,
        };
    }

    private function eventCount(string $cond, string $basis): array
    {
        return $this->count("select count(*) as num, null as den from sst_events where deleted_at is null and status <> 'discarded' and {$cond} and {$this->day('occurred_at')} between ? and ?"
            .$this->eventsPop().$this->siteSql('site_id'), [$this->from, $this->to], $basis);
    }

    /** RN-EST-09: sobre los trabajadores expuestos al agente, nunca sobre el total de la empresa. */
    private function diseaseRate(): array
    {
        $n = (int) DB::selectOne("select count(*) as n from sst_events where deleted_at is null and status <> 'discarded' and event_type = 'occupational_disease' and {$this->day('occurred_at')} between ? and ?"
            .$this->eventsPop().$this->siteSql('site_id'), [$this->from, $this->to])->n;
        if ($this->statPopulation() === 'contractor') {
            return $this->none('No hay trabajadores de contratistas con exposición declarada en Monitoreo de agentes.', $n);
        }
        $exposed = (int) DB::selectOne("select count(distinct worker_id) as n from worker_exposures where status = 'active' and valid_from <= ?::date and valid_until >= ?::date"
            .$this->siteSql('site_id'), [$this->to, $this->from])->n;
        if ($exposed === 0) {
            return $this->none('Falta declarar trabajadores expuestos en Monitoreo de agentes: la tasa se calcula solo sobre ellos.', $n);
        }
        $factor = LegalParams::number('frequency_index_factor', 1000000);
        $v = round($n * $factor / $exposed, 2);

        return ['value' => $v, 'numerator' => $n, 'denominator' => $exposed, 'label' => $this->fmt($v), 'basis' => "{$n} enfermedades ocupacionales × {$this->fmt($factor)} / {$exposed} trabajadores expuestos"];
    }

    private function registeredHours(): array
    {
        $h = $this->hours();
        if ($h <= 0) {
            return $this->none($this->noHours());
        }

        return ['value' => round($h, 1), 'numerator' => round($h, 1), 'denominator' => null, 'label' => $this->fmt(round($h, 1)),
            'basis' => 'Horas-hombre '.$this->who().' registradas en el año.'];
    }

    /** Un mes está a tiempo si todas sus estadísticas se cerraron hasta stats_close_notice_days después de terminar. */
    private function closedOnTime(int $year): array
    {
        $days = (int) LegalParams::number('stats_close_notice_days', 10);
        // Los meses anteriores a que la empresa usara el sistema no cuentan en su contra.
        $since = DB::selectOne('select least((select min(make_date(period_year, period_month, 1)) from man_hours where deleted_at is null),
                (select min(make_date(period_year, period_month, 1)) from monthly_statistics where deleted_at is null)) as d')->d;
        $due = $done = 0;
        for ($m = 1; $m <= 12 && $since; $m++) {
            $start = sprintf('%d-%02d-01', $year, $m);
            $limit = date('Y-m-d', strtotime(date('Y-m-t', strtotime($start))." +{$days} days"));
            if ($start < $since || $limit > $this->today) {
                continue;
            }
            $due++;
            $r = DB::selectOne("select count(*) as n, count(*) filter (where is_closed and {$this->day('closed_at')} <= ?) as ok from monthly_statistics
                                 where deleted_at is null and period_year = ? and period_month = ?".$this->siteSql('site_id', true), [$limit, $year, $m]);
            $done += $r->n > 0 && (int) $r->n === (int) $r->ok ? 1 : 0;
        }

        return $this->share($done, $due, "meses de estadísticas cerrados dentro de los {$days} días siguientes");
    }

    /** Periodos de N meses ya terminados dentro del mandato de cada comité, y en cuántos se hizo lo exigido. */
    private function committeePeriods(string $param, array $types, callable $done, string $basis): array
    {
        $every = max(1, (int) LegalParams::number($param, 1));
        $num = $den = 0;
        foreach (DB::select("select id, site_id, coalesce(period_start_on, installation_on) as since, period_end_on as until from committees
                              where deleted_at is null and status <> 'forming' and committee_type = any(?::text[])".$this->siteSql('site_id', true), ['{'.implode(',', $types).'}']) as $c) {
            $a = date('Y-m-01', strtotime(max($this->from, $c->since ?? $this->from)));
            $end = min($this->to, $c->until ?? $this->to);
            while (($b = date('Y-m-d', strtotime("{$a} +{$every} months -1 day"))) <= $end) {
                $den++;
                $num += $done($c, $a, $b) ? 1 : 0;
                $a = date('Y-m-d', strtotime("{$b} +1 day"));
            }
        }

        return $this->share($num, $den, $basis);
    }

    /** Última meta con avance de cada objetivo del año; un objetivo sin medir cuenta 0. */
    private function objectivesProgress(int $year): array
    {
        $r = DB::selectOne(
            "select count(*) as den, coalesce(sum(least(100, greatest(0, coalesce(t.pct, 0)))) / 100, 0) as num from sst_objectives o
               left join lateral (select achievement_pct as pct from objective_targets where objective_id = o.id and deleted_at is null and achievement_pct is not null
                                    order by target_on desc nulls first, measured_at desc nulls last limit 1) t on true
              where o.deleted_at is null and o.year = ? and o.status not in ('draft', 'cancelled')", [$year]);

        return $this->share(round((float) $r->num, 2), (float) $r->den, 'objetivos logrados en promedio');
    }

    /** Lo que el plan aprobado manda hacer: actividades-mes del programa anual y temas del programa de capacitación hasta la fecha. */
    private function planProgress(int $year): array
    {
        if (! DB::selectOne("select 1 as ok from annual_plans where deleted_at is null and year = ? and status in ('approved', 'current', 'closed') limit 1", [$year])) {
            return $this->none('No hay un Plan Anual de SST aprobado en el año.');
        }
        $p = ProgramProgress::programFor($year);
        $t = $p ? ProgramProgress::total($p->id, $year) : ['planned' => 0, 'executed' => 0.0];
        $c = DB::selectOne("select count(*) filter (where i.status = 'done') as num, count(*) as den from training_program_items i join training_programs p on p.id = i.training_program_id
                             where i.deleted_at is null and p.deleted_at is null and i.status <> 'cancelled' and p.year = ? and i.planned_month <= ?", [$year, (int) substr($this->to, 5, 2)]);

        return $this->share($t['executed'] + $c->num, $t['planned'] + $c->den, 'actividades y capacitaciones del plan hechas a la fecha');
    }
}
