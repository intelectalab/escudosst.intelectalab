<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de indicadores del kit v1.10 (M-DSH): los que faltaban, como definiciones globales sin umbrales (DA-74: los fija cada
 * empresa). No se repite «safe_behavior_index»: es el mismo cálculo que «safe_behavior», que ya existe.
 * Los índices ya guardados de una empresa que no suma contratistas eran del personal propio: se marcan así (RN-DSH-09).
 */
return new class extends Migration
{
    /** código, nombre, módulo, fórmula, unidad, dirección, granularidad, función requerida, parámetro del que depende */
    private const KPIS = [
        ['cap_matrix_coverage', 'Cobertura de la matriz de capacitación por cargo', 'CAP', 'cap_matrix_coverage_pct', '%', 'higher_better', 'monthly', 'CAP', null],
        ['cap_workers_fully_trained', 'Trabajadores con todas sus capacitaciones vigentes', 'CAP', 'cap_workers_fully_trained_pct', '%', 'higher_better', 'monthly', 'CAP', null],
        ['cap_certificates_expiring', 'Certificados por vencer dentro de la anticipación configurada', 'CAP', 'cap_certificates_expiring_count', 'certificados', 'lower_better', 'daily', 'CAP', 'training_expiry_notice_days'],
        ['cap_certificates_expired', 'Trabajadores con certificación vencida', 'CAP', 'cap_certificates_expired_count', 'trabajadores', 'lower_better', 'daily', 'CAP', null],
        ['cap_training_hours_per_worker', 'Horas de capacitación por trabajador en el periodo', 'CAP', 'cap_training_hours_per_worker', 'horas', 'higher_better', 'monthly', 'CAP', 'min_trainings_per_year'],
        ['cap_induction_before_start', 'Inducciones completadas antes del inicio de labores', 'CAP', 'cap_induction_before_start_pct', '%', 'higher_better', 'monthly', 'CAP', null],
        ['aul_course_progress', 'Avance promedio de los cursos en curso', 'AUL', 'aul_course_progress_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_pass_rate', 'Tasa de aprobación por curso', 'AUL', 'aul_pass_rate_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_real_time_avg', 'Permanencia real promedio por curso', 'AUL', 'aul_real_time_hours_avg', 'horas', 'target', 'monthly', 'AUL', 'aul_idle_minutes'],
        ['aul_completion_on_commitment', 'Cursos culminados dentro del compromiso de culminación', 'AUL', 'aul_completion_on_commitment_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_inactive_enrollments', 'Matrículas sin iniciar o sin actividad reciente', 'AUL', 'aul_inactive_enrollments_pct', '%', 'lower_better', 'monthly', 'AUL', 'aul_inactive_learner_days'],
        ['aul_quiz_first_attempt_pass', 'Aprobación en el primer intento', 'AUL', 'aul_quiz_first_attempt_pass_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_recommendation_conversion', 'Conversión de recomendaciones a matrícula o compra', 'AUL', 'aul_recommendation_conversion_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_trainer_load', 'Cursos activos por capacitador', 'AUL', 'aul_trainer_active_courses', 'cursos', 'target', 'monthly', 'AUL', null],
        ['aul_forum_answer_sla', 'Consultas del foro respondidas dentro del plazo', 'AUL', 'aul_forum_answer_sla_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_forum_participation', 'Participación en los foros que cuentan para completar', 'AUL', 'aul_forum_participation_pct', '%', 'higher_better', 'monthly', 'AUL', null],
        ['aul_forum_moderation_backlog', 'Mensajes del foro pendientes de moderación', 'AUL', 'aul_forum_moderation_pending_count', 'mensajes', 'lower_better', 'daily', 'AUL', null],
        ['aul_scorm_commit_failures', 'Envíos de estado de paquetes SCORM rechazados', 'AUL', 'aul_scorm_rejected_commits_pct', '%', 'lower_better', 'monthly', 'AUL', null],
        ['aul_video_delivered_minutes', 'Minutos de video entregados por el proveedor de la empresa', 'AUL', 'aul_video_delivered_minutes', 'minutos', 'target', 'monthly', 'AUL', null],
        ['aul_video_processing_errors', 'Videos que no terminaron de procesarse en el proveedor', 'AUL', 'aul_video_processing_errors_count', 'videos', 'lower_better', 'daily', 'AUL', null],
        ['incidence_rate_diseases', 'Tasa de incidencia de enfermedades ocupacionales', 'EST', 'incidence_rate_diseases', 'índice', 'lower_better', 'monthly', 'EST', 'frequency_index_factor'],
        ['fatal_accidents_count', 'Accidentes de trabajo mortales', 'EST', 'fatal_accidents_count', 'accidentes', 'lower_better', 'monthly', 'EST', 'fatal_accident_notification_hours'],
        ['disabling_accidents_count', 'Accidentes de trabajo incapacitantes', 'EST', 'disabling_accidents_count', 'accidentes', 'lower_better', 'monthly', 'EST', null],
        ['lost_days_count', 'Días perdidos por accidente de trabajo', 'EST', 'lost_days_count', 'días', 'lower_better', 'monthly', 'EST', 'severity_index_factor'],
        ['dangerous_incidents_count', 'Incidentes peligrosos', 'EST', 'dangerous_incidents_count', 'incidentes', 'lower_better', 'monthly', 'EST', 'dangerous_incident_notification_hours'],
        ['man_hours_registered', 'Horas-hombre trabajadas registradas (base de todos los índices)', 'EST', 'man_hours_registered', 'horas', 'target', 'monthly', 'EST', null],
        ['statistics_closed_on_time', 'Cierre del registro de estadísticas del mes en plazo', 'EST', 'statistics_closed_on_time_pct', '%', 'higher_better', 'monthly', 'EST', 'stats_close_notice_days'],
        ['iperc_coverage', 'Puestos o procesos con IPERC vigente', 'IPC', 'iperc_coverage_pct', '%', 'higher_better', 'monthly', 'IPC', null],
        ['iperc_critical_uncontrolled', 'Riesgos intolerables o críticos sin control implementado', 'IPC', 'iperc_critical_uncontrolled_count', 'riesgos', 'lower_better', 'monthly', 'IPC', null],
        ['iperc_review_overdue', 'IPERC con revisión vencida', 'IPC', 'iperc_review_overdue_pct', '%', 'lower_better', 'monthly', 'IPC', null],
        ['iperc_risk_reduction', 'Riesgos que bajaron de nivel tras implementar el control', 'IPC', 'iperc_risk_reduction_pct', '%', 'higher_better', 'quarterly', 'IPC', null],
        ['investigations_on_time', 'Investigaciones de accidentes cerradas dentro del plazo', 'INV', 'investigations_on_time_pct', '%', 'higher_better', 'monthly', 'INV', 'investigation_due_days'],
        ['investigation_root_cause_actions', 'Accidentes con acción correctiva derivada de la causa raíz', 'INV', 'investigation_root_cause_actions_pct', '%', 'higher_better', 'monthly', 'INV', null],
        ['audit_program_compliance', 'Auditorías ejecutadas vs. programadas', 'AUI', 'audit_program_compliance_pct', '%', 'higher_better', 'quarterly', 'AUI', 'external_audit_frequency_years'],
        ['audit_findings_closed', 'Hallazgos de auditoría cerrados en plazo', 'AUI', 'audit_findings_closed_pct', '%', 'higher_better', 'monthly', 'AUI', null],
        ['committee_meetings_held', 'Reuniones del comité realizadas vs. exigidas', 'COM', 'committee_meetings_held_pct', '%', 'higher_better', 'monthly', 'COM', 'committee_ordinary_meeting_months'],
        ['committee_agreements_done', 'Acuerdos del comité cumplidos', 'COM', 'committee_agreements_done_pct', '%', 'higher_better', 'monthly', 'COM', null],
        ['committee_inspections_done', 'Inspecciones del comité realizadas', 'COM', 'committee_inspections_done_pct', '%', 'higher_better', 'quarterly', 'COM', 'committee_inspection_frequency_months'],
        ['registers_up_to_date', 'Registros obligatorios al día', 'REG', 'registers_up_to_date_pct', '%', 'higher_better', 'monthly', 'REG', null],
        ['documents_acknowledged', 'Documentos con acuse de recibo en plazo', 'DOC', 'documents_acknowledged_pct', '%', 'higher_better', 'monthly', 'DOC', null],
        ['sunafil_requirements_closed', 'Requerimientos de SUNAFIL atendidos en plazo', 'SUN', 'sunafil_requirements_closed_pct', '%', 'higher_better', 'monthly', 'SUN', null],
        ['objectives_progress', 'Avance de los objetivos SST del año', 'POL', 'objectives_progress_pct', '%', 'higher_better', 'quarterly', 'POL', null],
        ['annual_plan_progress', 'Avance del Plan Anual de SST', 'PLA', 'annual_plan_progress_pct', '%', 'higher_better', 'monthly', 'PLA', null],
        ['management_review_done', 'Revisión por la dirección realizada en el año', 'RVD', 'management_review_done_pct', '%', 'higher_better', 'yearly', 'RVD', null],
        ['corrective_action_closure_days', 'Tiempo promedio de cierre de una acción correctiva', 'ACR', 'corrective_action_closure_days_avg', 'días', 'lower_better', 'monthly', 'ACR', null],
        ['substandard_response_days', 'Tiempo de respuesta a un reporte de acto o condición subestándar', 'ACT', 'substandard_response_days_avg', 'días', 'lower_better', 'monthly', 'ACT', null],
        ['workers_reporting', 'Trabajadores que reportan actos o condiciones para prevenir accidentes', 'ACT', 'workers_reporting_pct', '%', 'higher_better', 'monthly', 'ACT', null],
        ['talks_executed', 'Charlas de cinco minutos ejecutadas vs. programadas', 'CH5', 'talks_executed_pct', '%', 'higher_better', 'monthly', 'CH5', null],
        ['ats_before_task', 'Tareas de alto riesgo con ATS antes de iniciar', 'ATS', 'ats_before_task_pct', '%', 'higher_better', 'monthly', 'ATS', null],
        ['permits_closed_properly', 'Permisos de alto riesgo cerrados con verificación en campo', 'PTR', 'permits_closed_properly_pct', '%', 'higher_better', 'monthly', 'PTR', null],
        ['drills_executed', 'Simulacros ejecutados vs. programados', 'SIM', 'drills_executed_pct', '%', 'higher_better', 'quarterly', 'SIM', null],
        ['drill_participation', 'Participación de trabajadores en simulacros', 'SIM', 'drill_participation_pct', '%', 'higher_better', 'quarterly', 'SIM', null],
        ['emergency_equipment_valid', 'Equipos de emergencia y botiquines operativos y vigentes', 'EQE', 'emergency_equipment_valid_pct', '%', 'higher_better', 'monthly', 'EQE', null],
        ['monitoring_executed', 'Monitoreos de agentes ejecutados vs. programados', 'MAG', 'monitoring_executed_pct', '%', 'higher_better', 'quarterly', 'MAG', null],
        ['monitoring_above_limit', 'Mediciones sobre el límite permisible sin control implementado', 'MAG', 'monitoring_above_limit_count', 'mediciones', 'lower_better', 'quarterly', 'MAG', null],
        ['psychosocial_coverage', 'Trabajadores evaluados en riesgo psicosocial', 'PSI', 'psychosocial_coverage_pct', '%', 'higher_better', 'yearly', 'PSI', null],
        ['psychosocial_high_risk_plan', 'Puestos en riesgo psicosocial alto con plan de intervención', 'PSI', 'psychosocial_high_risk_plan_pct', '%', 'higher_better', 'quarterly', 'PSI', null],
        ['ergonomic_assessments_done', 'Puestos críticos con evaluación ergonómica vigente', 'PSI', 'ergonomic_assessments_done_pct', '%', 'higher_better', 'quarterly', 'PSI', 'monitoring_frequency_months'],
        ['emo_program_compliance', 'EMO realizados vs. programados en el año', 'EMO', 'emo_program_compliance_pct', '%', 'higher_better', 'monthly', 'EMO', 'emo_periodic_months'],
        ['surveillance_coverage', 'Trabajadores en vigilancia médica según su exposición', 'VMD', 'surveillance_coverage_pct', '%', 'higher_better', 'quarterly', 'VMD', null],
        ['work_restrictions_applied', 'Restricciones vigentes con ajuste de puesto implementado', 'VUL', 'work_restrictions_applied_pct', '%', 'higher_better', 'monthly', 'VUL', null],
        ['absenteeism_rate', 'Tasa de ausentismo por descanso médico', 'DES', 'absenteeism_rate_pct', '%', 'lower_better', 'monthly', 'DES', null],
        ['sctr_coverage', 'Trabajadores de actividad de riesgo con SCTR vigente', 'SCT', 'sctr_coverage_pct', '%', 'higher_better', 'monthly', 'SCT', 'sctr_required_high_risk'],
        ['contractors_accredited', 'Contratistas con acreditación vigente', 'CTR', 'contractors_accredited_pct', '%', 'higher_better', 'monthly', 'CTR', null],
        ['contractor_workers_enabled', 'Trabajadores de contratista habilitados para ingresar', 'ING', 'contractor_workers_enabled_pct', '%', 'higher_better', 'monthly', 'ING', null],
        ['suppliers_homologated', 'Proveedores homologados vigentes', 'HOM', 'suppliers_homologated_pct', '%', 'higher_better', 'quarterly', 'HOM', null],
        ['risk_map_updated', 'Mapa de riesgos actualizado y publicado por sede', 'MAP', 'risk_map_updated_pct', '%', 'higher_better', 'quarterly', 'MAP', null],
        ['procedures_valid', 'Tareas críticas con procedimiento (PETS) vigente', 'PET', 'procedures_valid_pct', '%', 'higher_better', 'quarterly', 'PET', null],
        ['change_risk_assessed', 'Cambios con evaluación de riesgo previa a su ejecución', 'MOC', 'change_risk_assessed_pct', '%', 'higher_better', 'quarterly', 'MOC', null],
        ['budget_execution', 'Ejecución del presupuesto SST del año', 'PRE', 'budget_execution_pct', '%', 'target', 'monthly', 'PRE', null],
        ['iso_requirements_compliance', 'Cumplimiento de los requisitos ISO 45001', 'ISO', 'iso_requirements_compliance_pct', '%', 'higher_better', 'quarterly', 'ISO', null],
        ['environmental_commitments', 'Compromisos ambientales cumplidos en plazo', 'AMB', 'environmental_commitments_pct', '%', 'higher_better', 'quarterly', 'AMB', null],
    ];

    public function up(): void
    {
        foreach (self::KPIS as $k) {
            DB::connection('platform')->insert(
                'insert into kpi_definitions (company_id, code, name, module_code, formula_key, unit, direction, granularity, required_feature, legal_parameter_key, is_active)
                 select null, ?, ?, ?, ?, ?, ?, ?, ?, ?, true where not exists (select 1 from kpi_definitions where company_id is null and code = ?)', [...$k, $k[0]]);
        }
        $app = DB::connection('pgsql');
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            $app->transaction(function () use ($app, $c) {
                $app->select("select set_config('app.company_id', ?, true)", [$c->id]);
                $app->update(
                    "update kpi_snapshots s set population = 'own' from kpi_definitions k
                      where k.id = s.kpi_definition_id and k.formula_key in ('frequency_index', 'severity_index', 'accident_rate') and s.population = 'all'
                        and not coalesce((select lower(p.value) in ('true', '1') from legal_parameters p where p.key = 'include_contractors_in_stats' and (p.company_id is null or p.company_id = ?)
                              and p.valid_from <= current_date and (p.valid_to is null or p.valid_to >= current_date) and p.deleted_at is null
                              order by p.company_id nulls last, p.valid_from desc limit 1), false)", [$c->id]);
            });
        }
    }

    public function down(): void
    {
    }
};
