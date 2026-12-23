<?php

namespace App\Modules\REC\Rules;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Reglas de negocio propias de una tabla, encima de la validación común del motor.
 * prepare() puede ajustar $values y agregar columnas calculadas en $extra (col => [expresión SQL, valores]).
 */
abstract class RecordRules
{
    /** @var array<string, class-string<RecordRules>> */
    private const MAP = [
        'sites' => TenRules::class,
        'areas' => TenRules::class,
        'positions' => TenRules::class,
        'work_shifts' => TenRules::class,
        'workers' => WorkerRules::class,
        'worker_assignments' => WorkerRules::class,
        'iperc_matrices' => IpercRules::class,
        'iperc_versions' => IpercRules::class,
        'risk_criteria' => IpercRules::class,
        'iperc_rows' => IpercRules::class,
        'iperc_controls' => IpercRules::class,
        'corrective_actions' => AcrRules::class,
        'action_evidences' => AcrRules::class,
        'inspections' => InsRules::class,
        'findings' => InsRules::class,
        'inspection_templates' => InsRules::class,
        'inspection_template_items' => InsRules::class,
        'annual_programs' => ProgramRules::class,
        'program_activities' => ProgramRules::class,
        'activity_executions' => ProgramRules::class,
        'training_programs' => ProgramRules::class,
        'training_program_items' => ProgramRules::class,
        'trainings' => ProgramRules::class,
        'training_sessions' => ProgramRules::class,
        'position_training_requirements' => ProgramRules::class,
        'training_attendances' => ProgramRules::class,
        'training_certificates' => ProgramRules::class,
        'training_evaluations' => ProgramRules::class,
        'sst_events' => EventRules::class,
        'event_people' => EventRules::class,
        'event_notifications' => EventRules::class,
        'investigations' => EventRules::class,
        'investigation_causes' => EventRules::class,
        'investigation_team' => EventRules::class,
        'ppe_deliveries' => PpeCommitteeRules::class,
        'ppe_stock_movements' => PpeCommitteeRules::class,
        'committees' => PpeCommitteeRules::class,
        'committee_meetings' => PpeCommitteeRules::class,
        'meeting_agreements' => PpeCommitteeRules::class,
        'baseline_assessments' => DiagnosticRules::class,
        'baseline_items' => DiagnosticRules::class,
        'legal_requirements' => DiagnosticRules::class,
        'requirement_evaluations' => DiagnosticRules::class,
        'monthly_statistics' => DiagnosticRules::class,
        'sst_policies' => DocsFieldRules::class,
        'risst_versions' => DocsFieldRules::class,
        'procedure_versions' => DocsFieldRules::class,
        'document_versions' => DocsFieldRules::class,
        'documents' => DocsFieldRules::class,
        'substandard_reports' => DocsFieldRules::class,
        'report_points' => DocsFieldRules::class,
        'safety_talks' => DocsFieldRules::class,
        'ats_forms' => DocsFieldRules::class,
        'ats_steps' => DocsFieldRules::class,
        'ats_participants' => DocsFieldRules::class,
        'talk_attendances' => DocsFieldRules::class,
        'behavior_observations' => FieldOpsRules::class,
        'sst_objectives' => PlanningRules::class,
        'baseline_gaps' => PlanningRules::class,
        'behavior_observation_items' => FieldOpsRules::class,
        'first_aid_kit_items' => FieldOpsRules::class,
        'brigade_members' => FieldOpsRules::class,
        'brigades' => FieldOpsRules::class,
        'drills' => DocsFieldRules::class,
        'objective_targets' => DocsFieldRules::class,
        'risst_deliveries' => DocsFieldRules::class,
        'document_acknowledgements' => DocsFieldRules::class,
        'equipment_checks' => DocsFieldRules::class,
        'emergency_equipment' => DocsFieldRules::class,
        'annual_plans' => ImprovementRules::class,
        'annual_plan_items' => ImprovementRules::class,
        'audits' => ImprovementRules::class,
        'audit_findings' => ImprovementRules::class,
        'audit_checklist_items' => ImprovementRules::class,
        'management_reviews' => ImprovementRules::class,
        'management_review_outputs' => ImprovementRules::class,
        'measurements' => ImprovementRules::class,
        'change_requests' => ImprovementRules::class,
        'change_reviews' => ImprovementRules::class,
        'monitoring_campaigns' => ImprovementRules::class,
        'ergonomic_assessments' => ImprovementRules::class,
        'fitness_status' => PeopleRules::class,
        'medical_exam_orders' => PeopleRules::class,
        'absences' => PeopleRules::class,
        'contractors' => PeopleRules::class,
        'contractor_workers' => PeopleRules::class,
        'contractor_documents' => PeopleRules::class,
        'contractor_accreditations' => PeopleRules::class,
        'credentials' => PeopleRules::class,
        'work_permits' => PeopleRules::class,
        'budget_lines' => PeopleRules::class,
        'budgets' => PeopleRules::class,
        'permit_approvals' => PeopleRules::class,
        'permit_checks' => PeopleRules::class,
        'notifications' => PeopleRules::class,
        'notification_deliveries' => PeopleRules::class,
        'budget_executions' => PeopleRules::class,
        'sctr_policies' => AddonRules::class,
        'sctr_coverages' => AddonRules::class,
        'access_events' => AddonRules::class,
        'vendor_evaluations' => AddonRules::class,
        'vendor_evaluation_templates' => AddonRules::class,
        'questions' => AddonRules::class,
        'environmental_aspects' => AddonRules::class,
        'waste_records' => AddonRules::class,
        'work_adjustments' => AddonRules::class,
        'signature_requests' => AddonRules::class,
        'risk_maps' => DocsFieldRules::class,
        'register_exports' => DocsFieldRules::class,
        'risk_map_markers' => DocsFieldRules::class,
        'psychosocial_surveys' => PsiRules::class,
        'psychosocial_responses' => PsiRules::class,
        'course_offers' => VtaOfferRules::class,
        'courses' => AulRules::class,
        'course_lessons' => AulRules::class,
        'course_enrollments' => AulRules::class,
        'recommendation_rules' => AulRules::class,
        'payment_gateways' => VtaRules::class,
        'api_clients' => ApiRules::class,
        'webhooks' => ApiRules::class,
        'arco_requests' => PrivacyRules::class,
        'data_breaches' => PrivacyRules::class,
    ];

    public static function for(string $table): ?self
    {
        $class = self::MAP[$table] ?? null;

        return $class ? app($class) : null;
    }

    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void {}

    public function after(string $op, array $res, string $id, array $values, ?object $current): void {}

    public function prepareDelete(array $res, object $current): void {}

    /** Después de archivar o borrar un registro (p. ej. recalcular totales que dependían de él). */
    public function afterDelete(array $res, object $current): void {}

    /** Datos que se entregan una sola vez en la respuesta de creación (p. ej. un secreto recién generado). */
    public function reveal(array $res, string $id): array
    {
        return [];
    }

    protected function fail(string $field, string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $message, ['errors' => [$field => [$message]]]);
    }

    /** Conflicto con otros datos (dependencias, duplicados, segregación de funciones): 409 conflict (docs/08 §7). */
    protected function conflict(string $message): never
    {
        throw new ApiProblem(409, 'conflict', 'No se puede hacer este cambio', $message);
    }

    /** RN-PLA-03, RN-PAS-07, RN-PCA-05, RN-RIS-03 y RN-COM-08: un acuerdo del comité solo vale si su sesión tuvo quórum. */
    protected function meetingWithQuorum(?string $meeting, string $what): void
    {
        if (! DB::selectOne('select 1 as ok from committee_meetings where id = ? and quorum_reached and deleted_at is null', [$meeting])) {
            $this->fail('committee_meeting_id', "La sesión elegida no tiene quórum registrado: {$what} se aprueba en una sesión con quórum.");
        }
    }

    /** El estado del registro no permite el cambio pedido (máquinas de estado, docs/06): 409 invalid_transition (docs/08 §6-7). */
    protected function invalidTransition(string $message): never
    {
        throw ApiProblem::invalidTransition($message);
    }

    /**
     * Correlativos y saldos sin carreras: dos altas a la vez de la misma serie (código, número, fila, stock de un EPP)
     * esperan su turno. El bloqueo dura hasta el fin de la transacción de la petición, así la segunda ya ve la primera.
     */
    protected function lockSeries(string $series): void
    {
        $company = app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId : '';
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ["serie:{$company}:{$series}"]);
    }

    /** Valor final del campo: el nuevo si se envía, si no el actual. */
    protected function value(array $values, ?object $current, string $field): mixed
    {
        return array_key_exists($field, $values) ? $values[$field] : ($current?->{$field} ?? null);
    }
}
