<?php

namespace App\Modules\REC;

use App\Core\Support\Xlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Informes imprimibles de planificación (§11 de las fichas):
 *  GET /reports/sst_policies/{id}         M-POL: política con aprobación y firmas, y la matriz de objetivos y metas con su avance
 *  GET /reports/risst_versions/{id}       M-RIS: RISST con su aprobación y el acta de la sesión del comité que lo aprobó
 *  GET /reports/annual_plans/{id}         M-PLA: Plan Anual con objetivos, actividades y sesión de aprobación del comité
 *  GET /reports/annual_programs/{id}      M-PAS: Programa Anual con cronograma por mes y avance ejecutado vs. programado
 *  GET /reports/baseline_assessments/{id} M-LBA: línea base por lineamiento, brechas y plan de cierre, con firmas
 *  GET /reports/legal_matrix              M-MRL: matriz de requisitos legales con su último resultado
 */
class PlanningReportsController extends FieldReportsController
{
    public function policy(string $id): JsonResponse
    {
        $this->can('pol.sst_policies.read');
        $p = $this->row('sst_policies', $id, 'La política no existe o es de otra empresa.');
        $objectives = DB::select(
            'select o.id, o.code, o.title, o.indicator, o.baseline_value, o.target_value, o.unit, o.status, u.full_name as responsible
               from sst_objectives o left join users u on u.id = o.responsible_user_id
              where o.deleted_at is null and (o.policy_id = ? or (o.policy_id is null and o.year = extract(year from now()))) order by o.code', [$id]);
        foreach ($objectives as $o) {
            $o->targets = DB::select('select period_label, target_on, target_value, actual_value, achievement_pct, status from objective_targets where objective_id = ? and deleted_at is null order by target_on', [$o->id]);
            unset($o->id);
        }

        return response()->json(['data' => [
            'company' => $this->company(),
            'policy' => ['title' => $p->title, 'version_number' => $p->version_number, 'status' => $p->status, 'content_html' => $p->content_html, 'effective_on' => $p->effective_on,
                'review_due_on' => $p->review_due_on, 'approved_at' => $p->approved_at, 'approved_by' => $this->person($p->approved_by, null), 'prepared_by' => $this->person($p->prepared_by, null)],
            'objectives' => $objectives,
            'signatures' => $this->signatures('sst_policies', $id),
        ]]);
    }

    /** GET /reports/risst_versions/{id} — M-RIS: el RISST con su aprobación, firmas y el acta de la sesión del comité que lo aprobó. */
    public function risst(string $id): JsonResponse
    {
        $this->can('ris.risst_versions.read');
        $r = $this->row('risst_versions', $id, 'El reglamento no existe o es de otra empresa.');
        $meeting = $r->committee_meeting_id ? DB::selectOne(
            'select m.id, m.number, m.meeting_type, m.held_at, m.scheduled_at, m.location, m.status from committee_meetings m where m.id = ?', [$r->committee_meeting_id]) : null;
        $agreements = $meeting ? DB::select('select number, description, due_on, status from meeting_agreements where meeting_id = ? and deleted_at is null order by number', [$meeting->id]) : [];

        return response()->json(['data' => [
            'company' => $this->company(),
            'risst' => ['title' => $r->title, 'version_number' => $r->version_number, 'status' => $r->status, 'content_html' => $r->content_html, 'file_id' => $r->file_id,
                'change_summary' => $r->change_summary, 'effective_on' => $r->effective_on, 'approved_at' => $r->approved_at,
                'approved_by' => $this->person($r->approved_by, null), 'prepared_by' => $this->person($r->prepared_by, null)],
            'meeting' => $meeting,
            'agreements' => $agreements,
            'meeting_signatures' => $meeting ? $this->signatures('committee_meetings', $meeting->id) : [],
            'signatures' => $this->signatures('risst_versions', $id),
        ]]);
    }

    /** GET /reports/sst_events/{id}/notifications — M-ACC §11: constancias de notificación del evento (destinatario, plazo, número y fecha). */
    public function eventNotifications(string $id): JsonResponse
    {
        $this->can('acc.event_notifications.read');
        $e = $this->row('sst_events', $id, 'El evento no existe o es de otra empresa.');
        $rows = DB::select(
            'select n.authority, n.notification_type, n.deadline_at, n.notified_at, n.notification_number, n.channel, n.status, n.notes, n.late_reason, n.receipt_file_id is not null as has_receipt,
                    u.full_name as notified_by
               from event_notifications n left join users u on u.id = n.notified_by
              where n.event_id = ? and n.deleted_at is null order by n.deadline_at nulls last, n.created_at', [$id]);

        return response()->json(['data' => [
            'company' => $this->company(),
            'event' => ['code' => $e->code, 'event_type' => $e->event_type, 'occurred_at' => $e->occurred_at, 'site' => $this->name('sites', $e->site_id),
                'description' => $e->description],
            'notifications' => $rows,
        ]]);
    }

    public function plan(string $id): JsonResponse
    {
        $this->can('pla.annual_plans.read');
        $p = $this->row('annual_plans', $id, 'El plan no existe o es de otra empresa.');
        $items = DB::select(
            'select i.code, i.description, i.goal, i.indicator, i.resources, i.starts_on, i.ends_on, u.full_name as responsible, o.code as objective_code, o.title as objective
               from annual_plan_items i left join users u on u.id = i.responsible_user_id left join sst_objectives o on o.id = i.objective_id
              where i.annual_plan_id = ? and i.deleted_at is null order by o.code nulls last, i.sort_order, i.code', [$id]);
        $meeting = $p->committee_meeting_id ? DB::selectOne('select number, meeting_type, held_at, scheduled_at from committee_meetings where id = ?', [$p->committee_meeting_id]) : null;

        return response()->json(['data' => [
            'company' => $this->company(),
            'plan' => ['year' => $p->year, 'title' => $p->title, 'status' => $p->status, 'objectives_summary' => $p->objectives_summary, 'resources_text' => $p->resources_text,
                'approved_at' => $p->approved_at, 'approved_by' => $this->person($p->approved_by, null),
                'budget' => $p->budget_id ? DB::selectOne('select title, total_planned as total_amount, currency from budgets where id = ?', [$p->budget_id]) : null, 'meeting' => $meeting],
            'items' => $items,
            'signatures' => $this->signatures('annual_plans', $id),
            // M-PLA criterio 4: diagnóstico, política y programas vinculados.
            ...(function () use ($id) {
                $d = AnnualPlanDocs::data($id);

                return [
                    'baseline' => $d['baseline'] ? ['title' => $d['baseline']->title, 'assessment_on' => $d['baseline']->assessment_on, 'score_pct' => $d['baseline']->score_pct] : null,
                    'policy' => $d['policy'] ? ['title' => $d['policy']->title, 'version_number' => $d['policy']->version_number, 'effective_on' => $d['policy']->effective_on, 'content_html' => $d['policy']->content_html] : null,
                    'programs' => $d['programs'],
                ];
            })(),
        ]]);
    }

    public function program(string $id): JsonResponse
    {
        $this->can('pas.annual_programs.read');
        $p = $this->row('annual_programs', $id, 'El programa no existe o es de otra empresa.');
        $acts = DB::select(
            "select a.code, a.title, a.activity_type, a.planned_months, a.goal_quantity, a.executed_quantity, a.status, a.progress_pct, u.full_name as responsible,
                    (select array_agg(distinct extract(month from x.executed_on)::int) from activity_executions x where x.activity_id = a.id and x.deleted_at is null and x.verified_at is not null) as executed_months
               from program_activities a left join users u on u.id = a.responsible_user_id
              where a.program_id = ? and a.deleted_at is null and a.status <> 'cancelled' order by a.code", [$id]);
        foreach ($acts as $a) {
            $a->planned_months = array_map('intval', str_getcsv(trim((string) $a->planned_months, '{}')) ?: []);
            $a->executed_months = $a->executed_months ? array_map('intval', str_getcsv(trim((string) $a->executed_months, '{}'))) : [];
            $a->progress_pct = $a->progress_pct === null ? null : (float) $a->progress_pct;
        }
        $planned = array_sum(array_map(fn ($a) => count(array_filter($a->planned_months)), $acts));
        $done = array_sum(array_map(fn ($a) => count(array_intersect(array_filter($a->planned_months), $a->executed_months)), $acts));
        $meeting = $p->committee_meeting_id ? DB::selectOne('select number, meeting_type, held_at, scheduled_at from committee_meetings where id = ?', [$p->committee_meeting_id]) : null;

        return response()->json(['data' => [
            'company' => $this->company(),
            'program' => ['year' => $p->year, 'title' => $p->title, 'status' => $p->status, 'progress_pct' => $p->progress_pct === null ? null : (float) $p->progress_pct,
                'approved_at' => $p->approved_at, 'approved_by' => $this->person($p->approved_by, null), 'meeting' => $meeting],
            'activities' => $acts,
            'totals' => ['planned' => $planned, 'executed' => $done, 'pct' => $planned ? (int) round($done * 100 / $planned) : null],
            'signatures' => $this->signatures('annual_programs', $id),
        ]]);
    }

    /** M-PCA §11: programa anual de capacitación con sus temas, el acta o la firma del supervisor y el cumplimiento por tema. */
    public function trainingProgram(string $id): JsonResponse
    {
        $this->can('pca.training_programs.read');
        $p = $this->row('training_programs', $id, 'El programa no existe o es de otra empresa.');
        $items = DB::select(
            "select i.topic, i.training_type, i.is_mandatory_legal, i.target_audience,
                    (select string_agg(ps.name, ', ' order by ps.name) from positions ps where ps.id = any(i.target_positions)) as position,
                    i.planned_month, i.original_month, i.duration_minutes, i.modality, i.provider, i.status, u.full_name as responsible, t.title as training
               from training_program_items i left join users u on u.id = i.responsible_user_id left join trainings t on t.id = i.training_id
              where i.training_program_id = ? and i.deleted_at is null and i.status <> 'cancelled' order by i.planned_month nulls last, i.topic", [$id]);
        $meeting = $p->committee_meeting_id ? DB::selectOne('select number, meeting_type, held_at, scheduled_at from committee_meetings where id = ?', [$p->committee_meeting_id]) : null;

        return response()->json(['data' => [
            'company' => $this->company(),
            'program' => ['year' => $p->year, 'title' => $p->title, 'status' => $p->status, 'approved_at' => $p->approved_at, 'notes' => $p->notes, 'meeting' => $meeting],
            'items' => $items,
            'totals' => ['items' => count($items), 'mandatory' => count(array_filter($items, fn ($i) => $i->is_mandatory_legal)), 'done' => count(array_filter($items, fn ($i) => $i->status === 'done'))],
            'signatures' => $this->signatures('training_programs', $id),
        ]]);
    }

    /** M-PCA §11: cumplimiento por tema, puesto y trabajador (Excel). */
    public function trainingProgramXlsx(string $id): Response
    {
        $this->can('pca.training_programs.read');
        $p = $this->row('training_programs', $id, 'El programa no existe o es de otra empresa.');
        $c = $this->company();
        $rows = DB::select(
            "select i.topic, coalesce(ps.name, 'Toda la empresa') as position, w.full_name, '••••'||w.document_last4 as doc,
                    (select min(s.starts_at) from training_attendances a join training_sessions s on s.id = a.session_id and s.status = 'held' and s.deleted_at is null
                      where s.training_id = i.training_id and a.worker_id = w.id and a.attended and a.deleted_at is null) as attended_at
               from training_program_items i
               join workers w on w.status = 'active' and w.deleted_at is null and (cardinality(i.target_positions) = 0 or w.current_position_id = any(i.target_positions))
               left join positions ps on ps.id = w.current_position_id and cardinality(i.target_positions) > 0
              where i.training_program_id = ? and i.deleted_at is null and i.status <> 'cancelled'
              order by i.planned_month nulls last, i.topic, w.full_name", [$id]);
        $out = [['CUMPLIMIENTO DEL PROGRAMA ANUAL DE CAPACITACIÓN '.$p->year], ["{$c['legal_name']} · RUC {$c['ruc']}"], [$p->title.' · generado '.now('America/Lima')->format('d/m/Y H:i')], [],
            ['Tema', 'Puesto', 'Trabajador', 'Documento', 'Asistió', 'Fecha']];
        foreach ($rows as $r) {
            $out[] = [$r->topic, $r->position, $r->full_name, $r->doc, $r->attended_at ? 'Sí' : 'No', $r->attended_at ? date('d/m/Y', strtotime($r->attended_at)) : ''];
        }

        return response(Xlsx::build('Cumplimiento', $out, 5), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="cumplimiento-capacitacion-'.$p->year.'.xlsx"',
        ]);
    }

    public function baseline(string $id): JsonResponse
    {
        $this->can('lba.baseline_assessments.read');
        $b = $this->row('baseline_assessments', $id, 'El diagnóstico no existe o es de otra empresa.');
        $lineaments = DB::select(
            "select lineament_code, lineament_name, count(*) as total, count(*) filter (where result = 'compliant') as compliant,
                    count(*) filter (where result = 'partial') as partial, count(*) filter (where result = 'non_compliant') as non_compliant
               from baseline_items where assessment_id = ? and deleted_at is null group by lineament_code, lineament_name order by lineament_code", [$id]);
        $gaps = DB::select(
            'select g.description, g.priority, g.due_on, g.status, u.full_name as responsible, c.code as action_code
               from baseline_gaps g left join users u on u.id = g.responsible_user_id left join corrective_actions c on c.id = g.corrective_action_id
              where g.assessment_id = ? and g.deleted_at is null order by g.due_on nulls last', [$id]);

        return response()->json(['data' => [
            'company' => $this->company(),
            'assessment' => ['title' => $b->title, 'reference_norm' => $b->reference_norm, 'assessment_on' => $b->assessment_on, 'status' => $b->status, 'is_initial' => (bool) $b->is_initial,
                'score_pct' => $b->score_pct === null ? null : (float) $b->score_pct, 'total_items' => (int) $b->total_items, 'compliant_items' => (int) $b->compliant_items,
                'evaluator' => $b->evaluator_name ?: $this->person($b->evaluator_user_id, null), 'site' => $this->name('sites', $b->site_id),
                'approved_at' => $b->approved_at, 'approved_by' => $this->person($b->approved_by, null)],
            'lineaments' => $lineaments,
            'gaps' => $gaps,
            'signatures' => $this->signatures('baseline_assessments', $id),
        ]]);
    }

    public function legalMatrix(): JsonResponse
    {
        $this->can('mrl.legal_requirements.read');
        $rows = DB::select(
            "select n.norm_type, n.number, n.title as norm, r.article, r.requirement, r.applies, r.frequency, r.next_evaluation_on, r.status, u.full_name as responsible,
                    s.name as site, e.result as last_result, e.evaluated_on as last_evaluated_on
               from legal_requirements r join legal_norms n on n.id = r.legal_norm_id
               left join users u on u.id = r.responsible_user_id left join sites s on s.id = r.site_id
               left join lateral (select result, evaluated_on from requirement_evaluations x where x.legal_requirement_id = r.id and x.deleted_at is null
                                    order by x.evaluated_on desc limit 1) e on true
              where r.deleted_at is null and r.status <> 'repealed' order by n.norm_type, n.number, r.article");
        $count = array_count_values(array_map(fn ($r) => $r->last_result ?? 'not_evaluated', $rows));

        return response()->json(['data' => ['company' => $this->company(), 'rows' => $rows, 'counts' => $count, 'generated_at' => now('America/Lima')->toIso8601String()]]);
    }
}
