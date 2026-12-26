<?php

namespace App\Modules\DSH\Services\Formulas;

use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

/**
 * ESC-DSH-T04 y capacitación: salud ocupacional agregada (siempre con min_group_size, sin diagnósticos), contratistas, capacitación
 * y aula virtual. Los usa KpiService.
 */
trait PeopleFormulas
{
    private function people(string $key): ?array
    {
        $period = [$this->from, $this->to];

        return match ($key) {
            'emo_program_compliance_pct' => $this->health(fn () => $this->ratio(
                "select count(*) filter (where o.status in ('attended', 'result_registered', 'closed')) as num, count(*) as den from medical_exam_orders o join workers w on w.id = o.worker_id
                  where o.deleted_at is null and o.status <> 'cancelled' and {$this->day('o.scheduled_at')} between ? and ?".$this->workerScope(), $period, 'EMO realizados de los programados a la fecha')),
            'work_restrictions_applied_pct' => $this->health(fn () => $this->ratio(
                "select count(*) filter (where exists (select 1 from work_adjustments a where a.worker_id = w.id and a.deleted_at is null and a.status = 'active'
                                                          and (a.starts_on is null or a.starts_on <= ?::date) and (a.ends_on is null or a.ends_on >= ?::date))) as num, count(*) as den
                   from fitness_status f join workers w on w.id = f.worker_id and w.deleted_at is null and w.status = 'active'
                  where f.deleted_at is null and f.is_current and f.status = 'fit_with_restrictions' and (f.valid_until is null or f.valid_until >= ?)".$this->workerScope(),
                [$this->today, $this->today, $this->today], 'trabajadores con restricción que ya tienen su ajuste de puesto')),
            'absenteeism_rate_pct' => $this->health(fn () => $this->absenteeism()),
            'sctr_coverage_pct' => $this->health(fn () => $this->sctr()),
            'contractors_accredited_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from contractor_accreditations a where a.contractor_id = c.id and a.deleted_at is null and a.status in ('accredited', 'expiring')
                                                          and coalesce(a.expires_on, a.ends_on, ?::date) >= ?::date)) as num, count(*) as den
                   from contractors c where c.deleted_at is null and c.status in ('onboarding', 'active')", [$this->today, $this->today], 'contratistas con acreditación vigente'),
            'contractor_workers_enabled_pct' => $this->ratio(
                "select count(*) filter (where w.access_enabled) as num, count(*) as den from contractor_workers w join contractors c on c.id = w.contractor_id and c.deleted_at is null and c.status in ('onboarding', 'active')
                  where w.deleted_at is null and w.status <> 'inactive'", [], 'trabajadores de contratistas habilitados para ingresar'),
            'suppliers_homologated_pct' => $this->ratio(
                "select count(*) filter (where status = 'approved' and (valid_until is null or valid_until >= ?::date)) as num, count(*) as den from (
                    select distinct on (coalesce(contractor_id::text, vendor_ruc, vendor_name)) status, valid_until from vendor_evaluations
                     where deleted_at is null and status <> 'draft' and evaluated_on <= ?::date order by coalesce(contractor_id::text, vendor_ruc, vendor_name), evaluated_on desc, created_at desc) v",
                [$this->today, $this->to], 'proveedores evaluados con homologación vigente'),
            'cap_matrix_coverage_pct' => $this->ratio("select count(*) filter (where ok) as num, count(*) as den from ({$this->matrixSql()}) q", [$this->today, $this->today],
                'capacitaciones exigidas por el cargo que están vigentes'),
            'cap_workers_fully_trained_pct' => $this->ratio(
                "select count(*) filter (where all_ok) as num, count(*) as den from (select worker_id, bool_and(ok) as all_ok from ({$this->matrixSql()}) q group by worker_id) t", [$this->today, $this->today],
                'trabajadores con todas las capacitaciones de su cargo vigentes'),
            'cap_certificates_expiring_count' => $this->count(
                "select count(*) as num, null as den from training_certificates c join workers w on w.id = c.worker_id and w.deleted_at is null and w.status = 'active'
                  where c.deleted_at is null and c.status = 'validated' and c.expires_on between ?::date and ?::date + ?::int".$this->workerScope(),
                [$this->today, $this->today, $n = (int) LegalParams::number('training_expiry_notice_days', 30)], "certificados que vencen en los próximos {$n} días"),
            'cap_certificates_expired_count' => $this->count(
                "select count(distinct c.worker_id) as num, null as den from training_certificates c join workers w on w.id = c.worker_id and w.deleted_at is null and w.status = 'active'
                  where c.deleted_at is null and c.status in ('validated', 'expired') and c.expires_on < ?::date
                    and not exists (select 1 from training_certificates o where o.worker_id = c.worker_id and o.deleted_at is null and o.status = 'validated' and (o.expires_on is null or o.expires_on >= ?::date)
                                       and (o.training_id = c.training_id or o.course_id = c.course_id))".$this->workerScope(), [$this->today, $this->today],
                'trabajadores con un certificado vencido sin renovar'),
            'cap_training_hours_per_worker' => $this->average(
                "select coalesce(sum(h.hours), 0) as num, count(*) as den from workers w left join lateral (
                    select sum(coalesce(a.hours, extract(epoch from (s.ends_at - s.starts_at)) / 3600)) as hours from training_attendances a join training_sessions s on s.id = a.session_id and s.deleted_at is null
                     where a.worker_id = w.id and a.deleted_at is null and a.attended and {$this->day('s.starts_at')} between ? and ?) h on true
                  where w.deleted_at is null and w.status = 'active'".$this->workerScope(), $period, 'horas de capacitación por trabajador', 'trabajadores activos'),
            'cap_induction_before_start_pct' => $this->ratio(
                "select count(*) filter (where exists (select 1 from training_attendances a join training_sessions s on s.id = a.session_id and s.deleted_at is null and s.status <> 'cancelled' join trainings t on t.id = s.training_id
                                                        where a.worker_id = w.id and a.attended and a.deleted_at is null and t.training_type = 'induction' and {$this->day('s.starts_at')} <= w.hire_on)
                                          or exists (select 1 from training_certificates c join trainings t on t.id = c.training_id where c.worker_id = w.id and c.deleted_at is null and c.status in ('validated', 'expired')
                                                        and t.training_type = 'induction' and c.issued_on <= w.hire_on)) as num, count(*) as den
                   from workers w where w.deleted_at is null and w.hire_on between ? and ?".$this->workerScope(), $period, 'ingresos del año con la inducción hecha hasta su primer día'),
            'aul_course_progress_pct' => $this->share(...$this->pair(
                "select coalesce(sum(coalesce(e.progress_pct, 0)) / 100, 0) as num, count(*) as den from course_enrollments e join workers w on w.id = e.worker_id
                  where e.deleted_at is null and e.status in ('enrolled', 'in_progress')".$this->workerScope(), [], 'avance promedio de las matrículas en curso')),
            'aul_pass_rate_pct' => $this->ratio(
                "select count(*) filter (where e.status = 'completed' and coalesce(e.passed, true)) as num, count(*) as den from course_enrollments e join workers w on w.id = e.worker_id
                  where e.deleted_at is null and e.status in ('completed', 'failed') and {$this->day('coalesce(e.completed_at, e.last_activity_at, e.updated_at)')} between ? and ?".$this->workerScope(), $period,
                'matrículas terminadas en el año que aprobaron'),
            'aul_real_time_hours_avg' => $this->average(
                "select coalesce(sum(e.active_seconds_total), 0) / 3600.0 as num, count(*) as den from course_enrollments e join workers w on w.id = e.worker_id
                  where e.deleted_at is null and e.status = 'completed' and {$this->day('e.completed_at')} between ? and ?".$this->workerScope(), $period, 'horas reales en promedio', 'matrículas terminadas'),
            'aul_completion_on_commitment_pct' => $this->ratio(
                "select count(*) filter (where e.status = 'completed' and {$this->day('e.completed_at')} <= c.target_date) as num, count(*) as den
                   from completion_commitments c join course_enrollments e on e.id = c.enrollment_id and e.deleted_at is null and e.status <> 'cancelled' join workers w on w.id = e.worker_id
                  where c.target_date between ? and ?".$this->workerScope(), $period, 'cursos terminados en la fecha comprometida'),
            'aul_inactive_enrollments_pct' => $this->ratio(
                "select count(*) filter (where {$this->day('coalesce(e.last_activity_at, e.started_at, e.enrolled_at)')} < ?::date - ?::int) as num, count(*) as den
                   from course_enrollments e join workers w on w.id = e.worker_id where e.deleted_at is null and e.status in ('enrolled', 'in_progress')".$this->workerScope(),
                [$this->today, $n = (int) LegalParams::number('aul_inactive_learner_days', 7)], "matrículas abiertas sin actividad en los últimos {$n} días"),
            'aul_quiz_first_attempt_pass_pct' => $this->ratio(
                "select count(*) filter (where q.passed) as num, count(*) as den from quiz_attempts q join course_enrollments e on e.id = q.enrollment_id and e.deleted_at is null join workers w on w.id = e.worker_id
                  where q.deleted_at is null and q.attempt_number = 1 and q.status = 'graded' and {$this->day('coalesce(q.submitted_at, q.graded_at)')} between ? and ?".$this->workerScope(), $period,
                'exámenes aprobados en el primer intento'),
            'aul_recommendation_conversion_pct' => $this->ratio(
                "select count(*) filter (where converted_at is not null) as num, count(*) as den from course_recommendations where deleted_at is null and {$this->day('sent_at')} between ? and ?", $period,
                'recomendaciones enviadas que terminaron en matrícula o compra'),
            'aul_trainer_active_courses' => $this->average(
                "select count(distinct (p.trainer_user_id, p.course_id)) as num, count(distinct p.trainer_user_id) as den from trainer_permissions p join courses c on c.id = p.course_id and c.deleted_at is null and c.status = 'published'
                  where p.deleted_at is null and (p.valid_from is null or p.valid_from <= ?::date) and (p.valid_until is null or p.valid_until >= ?::date)", [$this->today, $this->today],
                'cursos por capacitador', 'capacitadores con curso asignado'),
            // Consultas del periodo ya respondidas o con el plazo vencido; las que siguen en plazo aún no se juzgan.
            'aul_forum_answer_sla_pct' => $this->ratio(
                "select count(*) filter (where q.first_answer_at <= q.due) as num, count(*) as den from (
                    select t.first_answer_at, t.created_at + make_interval(hours => coalesce(f.answer_sla_hours, ?::int)) as due from forum_threads t
                      join course_forums f on f.id = t.forum_id and f.deleted_at is null and f.forum_type = 'questions' join course_enrollments e on e.id = t.author_enrollment_id left join workers w on w.id = e.worker_id
                     where t.deleted_at is null and t.moderation_status = 'published' and {$this->day('t.created_at')} between ? and ?".$this->workerScope().') q where q.first_answer_at is not null or q.due <= now()',
                [max(1, (int) LegalParams::number('aul.forum_answer_sla_hours', 48)), ...$period], 'consultas del foro respondidas en plazo'),
            // Cuenta la lección obligatoria de foro con participación mínima (la da por hecha Forums::syncLesson).
            'aul_forum_participation_pct' => $this->ratio(
                "select count(*) filter (where coalesce((e.lesson_progress -> l.id::text ->> 'done')::boolean, false)) as num, count(*) as den from course_enrollments e join workers w on w.id = e.worker_id
                   join courses c on c.id = e.course_id and c.deleted_at is null and c.status in ('published', 'closed')
                   join course_forums f on f.course_id = e.course_id and f.deleted_at is null and f.counts_for_completion join course_lessons l on l.id = f.lesson_id and l.deleted_at is null and l.is_required
                  where e.deleted_at is null and e.status in ('enrolled', 'in_progress', 'completed')".$this->workerScope(), [], 'participantes que cumplieron el foro que exige su curso'),
            'aul_forum_moderation_pending_count' => $this->count(
                "select count(*) as num, null as den from forum_posts p join course_forums f on f.id = p.forum_id and f.deleted_at is null where p.deleted_at is null and p.moderation_status = 'pending'", [],
                'mensajes del foro esperando a un moderador'),
            'aul_scorm_rejected_commits_pct' => $this->ratio(
                "select coalesce(sum(t.rejected_commits_count), 0) as num, coalesce(sum(t.commits_count), 0) as den from scorm_tracking t join course_enrollments e on e.id = t.enrollment_id and e.deleted_at is null join workers w on w.id = e.worker_id
                  where t.deleted_at is null and {$this->day('coalesce(t.last_commit_at, t.created_at)')} between ? and ?".$this->workerScope(), $period, 'envíos de paquetes SCORM rechazados'),
            // Lo mide el aula: minutos realmente reproducidos. La cifra que factura el proveedor está en su panel.
            'aul_video_delivered_minutes' => $this->count(
                "select coalesce(sum(s.video_seconds), 0) / 60 as num, null as den from learning_activity_sessions s join course_lessons l on l.id = s.lesson_id and l.lesson_type = 'video'
                   join course_enrollments e on e.id = s.enrollment_id join workers w on w.id = e.worker_id where s.deleted_at is null and {$this->day('s.started_at')} between ? and ?".$this->workerScope(), $period,
                'minutos de video vistos en los cursos'),
            'aul_video_processing_errors_count' => $this->count("select count(*) as num, null as den from media_assets where deleted_at is null and processing_status = 'error'", [], 'videos que no terminaron de procesarse'),
            default => null,
        };
    }

    private function workerScope(): string
    {
        return $this->siteSql('w.current_site_id').$this->areaSql('w.current_area_id');
    }

    /** Trabajador × capacitación obligatoria de su cargo y si la tiene vigente (la misma regla de la matriz de CAP). */
    private function matrixSql(): string
    {
        return "select w.id as worker_id, (exists (select 1 from training_certificates c where c.worker_id = w.id and c.training_id = q.training_id and c.deleted_at is null and c.status = 'validated'
                                                      and (c.expires_on is null or c.expires_on >= ?::date))
                    or exists (select 1 from training_attendances a join training_sessions s on s.id = a.session_id where a.worker_id = w.id and s.training_id = q.training_id and a.deleted_at is null and s.deleted_at is null
                                  and a.attended and (q.renewal_months is null or {$this->day('s.starts_at')} >= ?::date - make_interval(months => q.renewal_months)))) as ok
                  from position_training_requirements q join workers w on w.current_position_id = q.position_id and w.deleted_at is null and w.status = 'active'
                 where q.deleted_at is null and coalesce(q.is_active, true) and q.training_id is not null and q.requirement_level = 'mandatory'".$this->workerScope();
    }

    /** RN-DES-01: días calendario o hábiles según lost_days_mode; solo descansos médicos, accidentes y enfermedades ocupacionales. */
    private function absenteeism(): array
    {
        $business = LegalParams::text('lost_days_mode', 'calendar') === 'business';
        $workday = $business ? " and extract(isodow from g.d) < 6 and not exists (select 1 from holidays h where h.holiday_on = g.d::date and h.scope = 'national' and h.is_non_working and h.deleted_at is null)" : '';
        $days = (int) DB::selectOne("select count(*) as n from generate_series(?::date, ?::date, interval '1 day') g(d) where true{$workday}", [$this->from, $this->to])->n;
        $lost = (int) DB::selectOne(
            "select count(*) as n from absences a join workers w on w.id = a.worker_id
               cross join lateral generate_series(greatest(a.starts_on, ?::date), least(coalesce(a.ends_on, ?::date), ?::date), interval '1 day') g(d)
              where a.deleted_at is null and a.status <> 'cancelled' and a.absence_type in ('medical_leave', 'occupational_accident', 'occupational_disease'){$workday}".$this->workerScope(),
            [$this->from, $this->to, $this->to])->n;
        $people = (int) DB::selectOne("select count(*) as n from workers w where w.deleted_at is null and w.status in ('active', 'on_leave')".$this->workerScope())->n;
        if ($people === 0 || $days === 0) {
            return $this->none('No hay trabajadores activos para medir.');
        }
        $pct = round($lost * 100 / ($people * $days), 2);

        return ['value' => $pct, 'numerator' => $lost, 'denominator' => $people * $days, 'group' => $people, 'label' => $this->fmt($pct).' %',
            'basis' => "{$lost} días de descanso médico de {$this->fmt($people * $days)} días-persona del periodo."];
    }

    /** Propios: puesto o sede que exige SCTR. Contratistas: los de riesgo alto o muy alto. Vigente = salud y pensión a la vez. */
    private function sctr(): array
    {
        $covered = fn (string $col) => "(select count(distinct p.coverage_kind) from sctr_coverages c join sctr_policies p on p.id = c.sctr_policy_id and p.deleted_at is null
                      where c.{$col} = w.id and c.deleted_at is null and c.status = 'covered' and p.coverage_kind in ('health', 'pension') and p.status <> 'cancelled'
                        and (c.covered_from is null or c.covered_from <= ?::date) and least(c.covered_until, p.ends_on, ?::date) >= ?::date) = 2";
        $parts = [];
        if ($this->population !== 'contractor') {
            $parts[] = "select {$covered('worker_id')} as ok from workers w left join positions ps on ps.id = w.current_position_id left join sites s on s.id = w.current_site_id
                         where w.deleted_at is null and w.status = 'active' and (coalesce(ps.requires_sctr, false) or coalesce(s.requires_sctr, false))".$this->siteSql('w.current_site_id');
        }
        if ($this->population !== 'own' && ! $this->site && ! $this->scopeSites) {
            $parts[] = "select {$covered('contractor_worker_id')} as ok from contractor_workers w join contractors k on k.id = w.contractor_id and k.deleted_at is null and k.status in ('onboarding', 'active')
                         where w.deleted_at is null and w.status = 'active' and k.risk_level in ('high', 'very_high')".($this->contractor ? " and k.id = '{$this->contractor}'::uuid" : '');
        }
        if (! $parts) {
            return $this->none('Los trabajadores de contratistas no se separan por sede.');
        }
        $t = $this->today;

        return $this->ratio('select count(*) filter (where ok) as num, count(*) as den from ('.implode(' union all ', $parts).') x', array_merge(...array_fill(0, count($parts), [$t, $t, $t])),
            'trabajadores de actividad de riesgo con SCTR de salud y pensión vigente');
    }
}
