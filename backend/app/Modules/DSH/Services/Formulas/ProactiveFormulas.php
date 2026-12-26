<?php

namespace App\Modules\DSH\Services\Formulas;

use App\Core\Support\LegalParams;
use App\Modules\ISO\IsoPseController;
use Illuminate\Support\Facades\DB;

/** ESC-DSH-T03: indicadores proactivos, y los de mapa de riesgos, PETS, cambios, presupuesto, ISO y ambiente. Los usa KpiService. */
trait ProactiveFormulas
{
    private function proactive(string $key): ?array
    {
        $period = [$this->from, $this->to];

        return match ($key) {
            'corrective_action_closure_days_avg' => $this->average(
                "select sum(greatest(0, {$this->day('completed_at')} - {$this->day('created_at')})) as num, count(*) as den from corrective_actions
                  where deleted_at is null and status in ('pending_verification', 'verified') and {$this->day('completed_at')} between ? and ?"
                    .$this->pop('contractor_id').$this->siteSql('site_id').$this->areaSql('area_id'), $period, 'días en promedio', 'acciones cerradas en el año'),
            'substandard_response_days_avg' => $this->average(
                "select sum(greatest(0, {$this->day('triaged_at')} - {$this->day('reported_at')})) as num, count(*) as den from substandard_reports
                  where deleted_at is null and triaged_at is not null and {$this->day('reported_at')} between ? and ?"
                    .$this->pop('contractor_id').$this->siteSql('site_id').$this->areaSql('area_id'), $period, 'días en promedio', 'reportes revisados'),
            'workers_reporting_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from substandard_reports r where r.deleted_at is null and not r.is_anonymous
                                                          and (r.reporter_worker_id = w.id or r.reporter_user_id = w.user_id) and {$this->day('r.reported_at')} between ? and ?)) as num, count(*) as den
                   from workers w where w.deleted_at is null and w.status = 'active'".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id'), $period,
                'trabajadores que reportaron con su nombre en el año'),
            'talks_executed_pct' => $this->ratio(
                "select count(*) filter (where status = 'closed') as num, count(*) as den from safety_talks where deleted_at is null and status <> 'cancelled' and talk_on between ? and ?"
                    .$this->siteSql('site_id').$this->areaSql('area_id'), $period, 'charlas realizadas de las programadas a la fecha'),
            'ats_before_task_pct' => $this->ratio(
                "select count(*) filter (where a.id is not null and not exists (select 1 from ats_participants p where p.ats_form_id = a.id and p.deleted_at is null and p.late_signature)) as num, count(*) as den
                   from work_permits w join permit_types t on t.id = w.permit_type_id and t.requires_ats
                   left join ats_forms a on a.id = w.ats_form_id and a.deleted_at is null and a.status in ('signed_by_team', 'active', 'closed', 'not_closed')
                  where w.deleted_at is null and {$this->day('w.activated_at')} between ? and ?".$this->pop('w.contractor_id').$this->siteSql('w.site_id').$this->areaSql('w.area_id'), $period,
                'tareas de alto riesgo con su ATS firmado antes de iniciar'),
            'permits_closed_properly_pct' => $this->ratio(
                "select count(*) filter (where w.status = 'closed' and w.area_left_safe and exists (select 1 from permit_checks c where c.work_permit_id = w.id and c.check_phase = 'closure' and c.deleted_at is null)) as num,
                        count(*) as den
                   from work_permits w where w.deleted_at is null and w.activated_at is not null and {$this->day('w.valid_until')} between ? and ?
                    and (w.status = 'closed' or {$this->day('w.valid_until')} < ?)".$this->pop('w.contractor_id').$this->siteSql('w.site_id').$this->areaSql('w.area_id'), [...$period, $this->today],
                'permisos terminados que se cerraron con verificación en campo'),
            'drills_executed_pct' => $this->ratio(
                "select count(*) filter (where status in ('executed', 'evaluated', 'closed')) as num, count(*) as den from drills
                  where deleted_at is null and status <> 'cancelled' and {$this->day('scheduled_at')} between ? and ?".$this->siteSql('site_id'), $period, 'simulacros ejecutados de los programados a la fecha'),
            'drill_participation_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from drill_participants p join drills d on d.id = p.drill_id where p.worker_id = w.id and p.attended and p.deleted_at is null and d.deleted_at is null
                                                          and d.status in ('executed', 'evaluated', 'closed') and {$this->day('coalesce(d.executed_at, d.scheduled_at)')} between ? and ?)) as num, count(*) as den
                   from workers w where w.deleted_at is null and w.status = 'active'".$this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id'), $period,
                'trabajadores que participaron en un simulacro en el año'),
            'emergency_equipment_valid_pct' => $this->ratio(
                "select count(*) filter (where ok) as num, count(*) as den from (
                    select status = 'operational' and least(expires_on, next_maintenance_on, next_recharge_on, next_hydrostatic_test_on, next_inspection_on) is distinct from null
                             and least(expires_on, next_maintenance_on, next_recharge_on, next_hydrostatic_test_on, next_inspection_on) >= ?::date
                             or status = 'operational' and least(expires_on, next_maintenance_on, next_recharge_on, next_hydrostatic_test_on, next_inspection_on) is null as ok
                      from emergency_equipment where deleted_at is null and status <> 'retired'".$this->siteSql('site_id').$this->areaSql('area_id')."
                    union all
                    select k.status = 'complete' and not exists (select 1 from first_aid_kit_items i where i.kit_id = k.id and i.deleted_at is null and i.expires_on < ?::date)
                      from first_aid_kits k where k.deleted_at is null and k.status <> 'retired'".$this->siteSql('k.site_id').$this->areaSql('k.area_id').') x', [$this->today, $this->today],
                'equipos de emergencia y botiquines operativos y vigentes'),
            'monitoring_executed_pct' => $this->ratio(
                "select count(*) filter (where status in ('results_loaded', 'closed')) as num, count(*) as den from monitoring_campaigns
                  where deleted_at is null and starts_on between ? and ?", $period, 'monitoreos ejecutados de los programados a la fecha'),
            'monitoring_above_limit_count' => $this->count(
                "select count(*) filter (where m.result = 'exceeds_limit' and coalesce(c.status, '') <> 'verified') as num, count(*) as den
                   from measurements m left join corrective_actions c on c.id = m.corrective_action_id and c.deleted_at is null left join monitoring_points p on p.id = m.monitoring_point_id
                  where m.deleted_at is null and m.status = 'approved' and {$this->day('m.measured_at')} between ? and ?".$this->siteSql('p.site_id').$this->areaSql('p.area_id'), $period,
                'mediciones sobre el límite sin control verificado'),
            'psychosocial_coverage_pct' => $this->psychosocialCoverage(),
            // La vigencia sale de monitoring_frequency_months: el plazo general para volver a medir un agente.
            'ergonomic_assessments_done_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from ergonomic_assessments e where e.position_id = p.id and e.deleted_at is null and e.status in ('completed', 'reviewed') and e.method not in ('standing_rest_32721', 'self_assessment_telework')
                                                          and e.assessed_on <= ?::date and e.assessed_on + make_interval(months => ?::int) >= ?::date)) as num, count(*) as den
                   from positions p left join areas a on a.id = p.area_id where p.deleted_at is null and p.status = 'active' and p.is_critical".$this->siteSql('a.site_id').$this->areaSql('p.area_id'),
                [$this->today, (int) LegalParams::number('monitoring_frequency_months', 12), $this->today], 'puestos críticos con evaluación ergonómica vigente'),
            'iperc_risk_reduction_pct' => $this->ratio(
                "select count(*) filter (where r.residual_score < r.risk_score and r.residual_level is distinct from r.risk_level) as num, count(*) as den
                   from iperc_matrices m join iperc_rows r on r.iperc_version_id = m.current_version_id and r.deleted_at is null
                  where m.deleted_at is null and m.status <> 'archived' and exists (select 1 from iperc_controls c where c.iperc_row_id = r.id and c.deleted_at is null and c.status in ('implemented', 'verified'))"
                    .$this->siteSql('m.site_id').$this->areaSql('m.area_id'), [], 'riesgos con control implementado que bajaron de nivel'),
            'risk_map_updated_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from risk_maps m where m.site_id = s.id and m.status = 'effective' and m.deleted_at is null)) as num, count(*) as den
                   from sites s where s.deleted_at is null and s.status = 'active'".$this->siteSql('s.id'), [], 'sedes con su mapa de riesgos vigente'),
            'procedures_valid_pct' => $this->ratio(
                "select count(*) filter (where v.id is not null and (p.next_review_on is null or p.next_review_on >= ?::date)) as num, count(*) as den
                   from procedures p left join procedure_versions v on v.id = p.current_version_id and v.status = 'current' and v.deleted_at is null
                  where p.deleted_at is null and p.status = 'active' and p.is_critical_task".$this->siteSql('p.site_id', true).$this->areaSql('p.area_id'), [$this->today],
                'tareas críticas con procedimiento vigente'),
            'change_risk_assessed_pct' => $this->ratio(
                "select count(*) filter (where iperc_version_id is not null or coalesce(risk_assessment, 'null'::jsonb) not in ('null'::jsonb, '{}'::jsonb, '[]'::jsonb)) as num, count(*) as den
                   from change_requests where deleted_at is null and {$this->day('implemented_at')} between ? and ?".$this->siteSql('site_id', true).$this->areaSql('area_id'), $period,
                'cambios ejecutados con su evaluación de riesgo'),
            'budget_execution_pct' => $this->budget(),
            'iso_requirements_compliance_pct' => $this->iso(),
            'environmental_commitments_pct' => $this->ratio(
                "select count(*) filter (where status in ('pending_verification', 'verified') and {$this->day('completed_at')} <= due_on) as num, count(*) as den from corrective_actions
                  where deleted_at is null and status <> 'cancelled' and source_type = 'environmental_aspect' and due_on between ? and ?".$this->siteSql('site_id').$this->areaSql('area_id'), $period,
                'compromisos ambientales cumplidos dentro de su plazo'),
            default => null,
        };
    }

    private function psychosocialCoverage(): array
    {
        if ($this->site || $this->scopeSites) {
            return $this->none('Las respuestas son anónimas: este indicador se calcula solo para toda la empresa.');
        }
        $s = DB::selectOne("select id from psychosocial_surveys where deleted_at is null and status <> 'draft' and starts_on between ? and ? order by starts_on desc limit 1", [$this->from, $this->to]);
        if (! $s) {
            return $this->none('No hay una encuesta psicosocial aplicada en el año.');
        }

        return $this->health(fn () => $this->ratio(
            "select least((select count(*) from psychosocial_responses where survey_id = ? and deleted_at is null), count(*)) as num, count(*) as den from workers where deleted_at is null and status = 'active'",
            [$s->id], 'trabajadores que respondieron la última encuesta psicosocial'));
    }

    private function budget(): array
    {
        $year = (int) substr($this->from, 0, 4);
        $r = DB::selectOne(
            "select sum(coalesce(nullif(b.total_approved, 0), b.total_planned)) as den,
                    (select coalesce(sum(e.amount), 0) from budget_executions e join budget_lines l on l.id = e.budget_line_id and l.deleted_at is null join budgets x on x.id = l.budget_id and x.deleted_at is null
                      where e.deleted_at is null and x.year = ? and x.status in ('approved', 'in_execution', 'closed') and e.executed_on <= ?) as num
               from budgets b where b.deleted_at is null and b.year = ? and b.status in ('approved', 'in_execution', 'closed')", [$year, $this->to, $year]);

        return (float) $r->den > 0 ? $this->share((float) $r->num, (float) $r->den, 'del presupuesto SST aprobado ya ejecutado') : $this->none('No hay un presupuesto SST aprobado en el año.');
    }

    private function iso(): array
    {
        $m = IsoPseController::coverage('ISO45001');

        return $m === null ? $this->none('No está cargada la norma ISO 45001 en el catálogo.') : $this->share($m['covered'], $m['applicable'], 'cláusulas de ISO 45001 con evidencia');
    }
}
