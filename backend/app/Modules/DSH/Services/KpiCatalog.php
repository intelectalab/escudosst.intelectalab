<?php

namespace App\Modules\DSH\Services;

/**
 * Lo que el catálogo dice de cada fórmula (SCR-DSH-03): cómo se calcula en palabras, si distingue personal propio de contratistas,
 * si se puede acotar a un área y dónde están sus registros. El cálculo está en KpiService y en Formulas/.
 */
final class KpiCatalog
{
    /**
     * fórmula => [cómo se calcula, distingue población, se acota por área, módulo de sus registros, tabla de sus registros].
     * MAIN: los indicadores del tablero principal, los que ven también el grupo, la consultora y los avisos.
     */
    private const MAIN = [
        'passt_progress_pct' => ['Actividades-mes ejecutadas ÷ actividades-mes programadas a la fecha', false, false],
        'training_compliance_pct' => ['Capacitaciones del programa realizadas ÷ programadas en el año', false, false],
        'inspection_compliance_pct' => ['Inspecciones ejecutadas ÷ inspecciones programadas a la fecha', false, true],
        'corrective_actions_overdue_count' => ['Acciones abiertas con la fecha límite pasada', true, true],
        'corrective_actions_on_time_pct' => ['Acciones cerradas dentro de su plazo ÷ acciones con plazo en el año', true, true],
        'legal_compliance_pct' => ['Requisitos cumplidos en su última evaluación ÷ requisitos aplicables evaluados', false, false],
        'baseline_score_pct' => ['Ítems cumplidos ÷ ítems de la última línea base', false, false],
        'ppe_compliance_pct' => ['Trabajadores con todo el EPP obligatorio vigente ÷ trabajadores con EPP exigido por su puesto', false, true],
        'emo_valid_pct' => ['Trabajadores con aptitud médica vigente ÷ trabajadores activos', false, true],
        'events_notified_on_time_pct' => ['Notificaciones hechas dentro del plazo ÷ notificaciones obligatorias', true, true],
        'frequency_index' => ['Accidentes incapacitantes y mortales × factor ÷ horas-hombre', true, false],
        'severity_index' => ['Días perdidos × factor ÷ horas-hombre', true, false],
        'accident_rate' => ['Índice de frecuencia × índice de gravedad ÷ divisor', true, false],
        'substandard_reports_count' => ['Reportes de actos y condiciones recibidos en el año', true, true],
        'credentials_enabled_pct' => ['Fotochecks habilitados ÷ fotochecks emitidos', false, false],
        'talk_coverage_pct' => ['Trabajadores con charla firmada hoy ÷ trabajadores activos', false, true],
        'ats_signed_before_start_pct' => ['ATS sin firmas tardías ÷ ATS firmados del año', true, true],
        'ats_late_signatures_count' => ['Firmas de ATS registradas después de iniciar', true, true],
        'risst_delivered_pct' => ['Trabajadores con el RISST vigente entregado y firmado ÷ trabajadores activos', false, true],
        'bbs_safe_pct' => ['Comportamientos seguros ÷ comportamientos observados en el año', false, true],
    ];

    private const MORE = [
        // Obligatorios y de fiscalización (ESC-DSH-T02)
        'incidence_rate_diseases' => ['Enfermedades ocupacionales × factor ÷ trabajadores expuestos al agente', true, false, 'ACC', 'sst_events'],
        'fatal_accidents_count' => ['Accidentes de trabajo mortales del año', true, false, 'ACC', 'sst_events'],
        'disabling_accidents_count' => ['Accidentes de trabajo incapacitantes del año', true, false, 'ACC', 'sst_events'],
        'lost_days_count' => ['Suma de días perdidos por accidentes del año', true, false, 'ACC', 'sst_events'],
        'dangerous_incidents_count' => ['Incidentes peligrosos del año', true, false, 'ACC', 'sst_events'],
        'man_hours_registered' => ['Suma de horas-hombre registradas en el año', true, false, 'EST', 'man_hours'],
        'statistics_closed_on_time_pct' => ['Meses cerrados dentro del plazo ÷ meses que ya debían cerrarse', false, false, 'EST', 'monthly_statistics'],
        'iperc_coverage_pct' => ['Puestos con una matriz IPERC vigente ÷ puestos activos', false, true, 'IPC', 'iperc_matrices'],
        'iperc_critical_uncontrolled_count' => ['Riesgos intolerables o críticos sin un control implementado', false, true, 'IPC', 'iperc_matrices'],
        'iperc_review_overdue_pct' => ['Matrices con la revisión vencida ÷ matrices activas', false, true, 'IPC', 'iperc_matrices'],
        'investigations_on_time_pct' => ['Investigaciones aprobadas dentro del plazo ÷ investigaciones con plazo cumplido', true, true, 'INV', 'investigations'],
        'investigation_root_cause_actions_pct' => ['Accidentes con acción correctiva desde su causa básica ÷ accidentes investigados', true, true, 'INV', 'investigations'],
        'audit_program_compliance_pct' => ['Auditorías ejecutadas ÷ auditorías programadas a la fecha', false, false, 'AUI', 'audits'],
        'audit_findings_closed_pct' => ['Hallazgos resueltos dentro del plazo ÷ hallazgos con plazo cumplido', false, false, 'AUI', 'audit_findings'],
        'committee_meetings_held_pct' => ['Periodos con reunión ordinaria realizada ÷ periodos exigidos ya terminados', false, false, 'COM', 'committee_meetings'],
        'committee_agreements_done_pct' => ['Acuerdos cumplidos ÷ acuerdos con fecha ya cumplida', false, false, 'COM', 'meeting_agreements'],
        'committee_inspections_done_pct' => ['Periodos con inspección del comité ÷ periodos exigidos ya terminados', false, false, 'INS', 'inspections'],
        'registers_up_to_date_pct' => ['Registros obligatorios generados en el año ÷ registros obligatorios', false, false, 'REG', null],
        'documents_acknowledged_pct' => ['Cargos firmados dentro del plazo ÷ cargos pedidos con plazo cumplido', false, true, 'DOC', 'documents'],
        'sunafil_requirements_closed_pct' => ['Expedientes listos antes de la comparecencia ÷ expedientes con comparecencia ya pasada', false, false, 'SUN', 'inspection_dossiers'],
        'objectives_progress_pct' => ['Promedio del avance de los objetivos del año (cada uno hasta 100 %)', false, false, 'POL', 'sst_objectives'],
        'annual_plan_progress_pct' => ['Actividades del programa anual y temas de capacitación hechos ÷ programados a la fecha', false, false, 'PLA', 'annual_plans'],
        'management_review_done_pct' => ['100 % si la revisión del año está completada; 0 % si falta', false, false, 'RVD', 'management_reviews'],
        // Proactivos (ESC-DSH-T03)
        'corrective_action_closure_days_avg' => ['Suma de días entre el registro y el cierre ÷ acciones cerradas en el año', true, true, 'ACR', 'corrective_actions'],
        'substandard_response_days_avg' => ['Suma de días entre el reporte y su revisión ÷ reportes revisados', true, true, 'ACT', 'substandard_reports'],
        'workers_reporting_pct' => ['Trabajadores que reportaron con su nombre ÷ trabajadores activos', false, true, 'ACT', 'substandard_reports'],
        'talks_executed_pct' => ['Charlas realizadas ÷ charlas programadas a la fecha', false, true, 'CH5', 'safety_talks'],
        'ats_before_task_pct' => ['Permisos activados con su ATS firmado a tiempo ÷ permisos activados que exigen ATS', true, true, 'PTR', 'work_permits'],
        'permits_closed_properly_pct' => ['Permisos cerrados con área segura y verificación de cierre ÷ permisos terminados', true, true, 'PTR', 'work_permits'],
        'drills_executed_pct' => ['Simulacros ejecutados ÷ simulacros programados a la fecha', false, false, 'SIM', 'drills'],
        'drill_participation_pct' => ['Trabajadores que participaron en algún simulacro ÷ trabajadores activos', false, true, 'SIM', 'drills'],
        'emergency_equipment_valid_pct' => ['Equipos y botiquines operativos y sin vencimientos ÷ equipos y botiquines', false, true, 'EQE', 'emergency_equipment'],
        'monitoring_executed_pct' => ['Campañas con resultados ÷ campañas programadas a la fecha', false, false, 'MAG', 'monitoring_campaigns'],
        'monitoring_above_limit_count' => ['Mediciones sobre el límite sin acción correctiva verificada', false, true, 'MAG', 'measurements'],
        'psychosocial_coverage_pct' => ['Respuestas de la última encuesta del año ÷ trabajadores activos', false, false, 'PSI', 'psychosocial_surveys'],
        'psychosocial_high_risk_plan_pct' => ['Puestos en riesgo alto con plan de intervención ÷ puestos en riesgo alto', false, false, 'PSI', null],
        'ergonomic_assessments_done_pct' => ['Puestos críticos con evaluación ergonómica vigente ÷ puestos críticos', false, true, 'PSI', 'ergonomic_assessments'],
        // Salud agregada y contratistas (ESC-DSH-T04)
        'emo_program_compliance_pct' => ['EMO realizados ÷ EMO programados a la fecha', false, true, 'EMO', 'medical_exam_orders'],
        'surveillance_coverage_pct' => ['Trabajadores expuestos con caso de vigilancia ÷ trabajadores expuestos', false, false, 'VMD', null],
        'work_restrictions_applied_pct' => ['Trabajadores con restricción y ajuste de puesto activo ÷ trabajadores con restricción vigente', false, true, 'VUL', 'work_adjustments'],
        'absenteeism_rate_pct' => ['Días de descanso médico ÷ (trabajadores × días del periodo)', false, true, 'DES', 'absences'],
        'sctr_coverage_pct' => ['Trabajadores con SCTR de salud y pensión vigente ÷ trabajadores de actividad de riesgo', true, false, 'SCT', 'sctr_coverages'],
        'contractors_accredited_pct' => ['Contratistas con acreditación vigente ÷ contratistas activos', false, false, 'CTR', 'contractors'],
        'contractor_workers_enabled_pct' => ['Trabajadores de contratista habilitados ÷ trabajadores de contratista activos', false, false, 'CTR', 'contractors'],
        'suppliers_homologated_pct' => ['Proveedores con homologación vigente ÷ proveedores evaluados', false, false, 'HOM', 'vendor_evaluations'],
        // Capacitación y aula virtual
        'cap_matrix_coverage_pct' => ['Capacitaciones exigidas por el cargo vigentes ÷ capacitaciones exigidas', false, true, 'CAP', 'position_training_requirements'],
        'cap_workers_fully_trained_pct' => ['Trabajadores con todas las capacitaciones de su cargo vigentes ÷ trabajadores con capacitaciones exigidas', false, true, 'CAP', 'position_training_requirements'],
        'cap_certificates_expiring_count' => ['Certificados que vencen dentro de los días de aviso', false, true, 'CAP', 'training_certificates'],
        'cap_certificates_expired_count' => ['Trabajadores con un certificado vencido y sin otro vigente del mismo tema', false, true, 'CAP', 'training_certificates'],
        'cap_training_hours_per_worker' => ['Horas de capacitación asistidas en el año ÷ trabajadores activos', false, true, 'CAP', 'trainings'],
        'cap_induction_before_start_pct' => ['Ingresos del año con inducción hasta su primer día ÷ ingresos del año', false, true, 'CAP', 'trainings'],
        'aul_course_progress_pct' => ['Promedio del avance de las matrículas en curso', false, true, 'AUL', null],
        'aul_pass_rate_pct' => ['Matrículas aprobadas ÷ matrículas terminadas en el año', false, true, 'AUL', null],
        'aul_real_time_hours_avg' => ['Horas de actividad real ÷ matrículas terminadas en el año', false, true, 'AUL', null],
        'aul_completion_on_commitment_pct' => ['Cursos terminados hasta la fecha comprometida ÷ compromisos con fecha cumplida', false, true, 'AUL', null],
        'aul_inactive_enrollments_pct' => ['Matrículas sin actividad en los días de aviso ÷ matrículas abiertas', false, true, 'AUL', null],
        'aul_quiz_first_attempt_pass_pct' => ['Exámenes aprobados en el primer intento ÷ primeros intentos calificados', false, true, 'AUL', null],
        'aul_recommendation_conversion_pct' => ['Recomendaciones que terminaron en matrícula o compra ÷ recomendaciones enviadas', false, false, 'AUL', null],
        'aul_trainer_active_courses' => ['Cursos publicados asignados ÷ capacitadores con curso asignado', false, false, 'AUL', null],
        'aul_forum_answer_sla_pct' => ['Consultas respondidas en plazo ÷ consultas del foro', false, false, 'AUL', null],
        'aul_forum_participation_pct' => ['Participantes que cumplieron el foro ÷ participantes con foro obligatorio', false, false, 'AUL', null],
        'aul_forum_moderation_pending_count' => ['Mensajes del foro por moderar', false, false, 'AUL', null],
        'aul_scorm_rejected_commits_pct' => ['Envíos rechazados ÷ envíos de paquetes SCORM', false, false, 'AUL', null],
        'aul_video_delivered_minutes' => ['Minutos de video entregados por el proveedor', false, false, 'AUL', null],
        'aul_video_processing_errors_count' => ['Videos que no terminaron de procesarse', false, false, 'AUL', null],
        // Otros módulos
        'iperc_risk_reduction_pct' => ['Riesgos que bajaron de nivel ÷ riesgos con un control implementado', false, true, 'IPC', 'iperc_matrices'],
        'risk_map_updated_pct' => ['Sedes con mapa de riesgos vigente ÷ sedes activas', false, false, 'MAP', 'risk_maps'],
        'procedures_valid_pct' => ['Tareas críticas con PETS vigente y revisión al día ÷ tareas críticas', false, true, 'PET', 'procedures'],
        'change_risk_assessed_pct' => ['Cambios ejecutados con evaluación de riesgo ÷ cambios ejecutados en el año', false, true, 'MOC', 'change_requests'],
        'budget_execution_pct' => ['Monto ejecutado ÷ presupuesto aprobado del año', false, false, 'PRE', 'budgets'],
        'iso_requirements_compliance_pct' => ['Cláusulas de ISO 45001 con evidencia ÷ cláusulas aplicables', false, false, 'ISO', 'iso_evidences'],
        'environmental_commitments_pct' => ['Acciones ambientales cerradas en plazo ÷ acciones ambientales con plazo cumplido', false, true, 'AMB', 'environmental_aspects'],
    ];

    /** RN-DSH-13: fórmulas del catálogo que todavía no se pueden calcular, con el motivo que se muestra. */
    private const PENDING = [
        'aul_forum_answer_sla_pct' => 'Se calculará cuando el aula tenga foros.',
        'aul_forum_participation_pct' => 'Se calculará cuando el aula tenga foros.',
        'aul_forum_moderation_pending_count' => 'Se calculará cuando el aula tenga foros.',
        'aul_scorm_rejected_commits_pct' => 'Se calculará cuando el aula reciba paquetes SCORM.',
        'aul_video_delivered_minutes' => 'Se calculará cuando la empresa conecte su proveedor de video.',
        'aul_video_processing_errors_count' => 'Se calculará cuando la empresa conecte su proveedor de video.',
        'surveillance_coverage_pct' => 'Los casos de vigilancia médica solo se leen con la identificación del médico: falta definir un conteo que no abra esos datos.',
        'psychosocial_high_risk_plan_pct' => 'Falta unir cada puesto en riesgo alto con su plan de intervención.',
    ];

    /** Índices y conteos de accidentes: sin elegir población siguen lo que la empresa fijó en Estadísticas (RN-EST-07). */
    private const STATISTICS = ['frequency_index', 'severity_index', 'accident_rate', 'incidence_rate_diseases', 'fatal_accidents_count', 'disabling_accidents_count',
        'lost_days_count', 'dangerous_incidents_count', 'man_hours_registered'];

    public static function formula(string $key): ?string
    {
        return (self::MAIN[$key] ?? self::MORE[$key] ?? null)[0] ?? null;
    }

    public static function byPopulation(string $key): bool
    {
        return (self::MAIN[$key] ?? self::MORE[$key] ?? null)[1] ?? false;
    }

    public static function byArea(string $key): bool
    {
        return (self::MAIN[$key] ?? self::MORE[$key] ?? null)[2] ?? false;
    }

    /** Fuera del tablero principal: se ve en «Todos los indicadores», en los tableros propios y en el catálogo. */
    public static function isMore(string $key): bool
    {
        return isset(self::MORE[$key]);
    }

    public static function pending(string $key): ?string
    {
        return self::PENDING[$key] ?? (isset(self::MAIN[$key]) || isset(self::MORE[$key]) ? null : 'Todavía no hay un cálculo para esta fórmula.');
    }

    public static function isStatistic(string $key): bool
    {
        return in_array($key, self::STATISTICS, true);
    }

    /** @return array{0: string|null, 1: string|null} módulo y tabla donde están sus registros */
    public static function records(string $key): array
    {
        return [self::MORE[$key][3] ?? null, self::MORE[$key][4] ?? null];
    }

    /** @return list<string> */
    public static function statistics(): array
    {
        return self::STATISTICS;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return [...array_keys(self::MAIN), ...array_keys(self::MORE)];
    }
}
