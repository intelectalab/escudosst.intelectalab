<?php

namespace App\Core\Support;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Ajustes propios de cada empresa para datos que la ficha deja a su criterio (sin valor por defecto inventado).
 * Se guardan con vigencia en legal_parameters (fila de la empresa, bajo RLS) o, las metas de un indicador, en la definición
 * propia del indicador (kpi_definitions de la empresa). Los cambia solo quien tiene el permiso indicado y cada cambio queda
 * en la bitácora (audit_logs). Sin valor, el sistema hace lo que dice la ayuda de cada ajuste.
 */
final class CompanySettings
{
    /**
     * Ajustes por clave: módulo, tipo (boolean | integer | list | choice | user | kpi_list | kpi_target), etiqueta, ayuda, permiso para verlo
     * y para cambiarlo. «kpi_target» guarda el umbral verde y ámbar del indicador «kpi».
     */
    public const DEFS = [
        'pas_overdue_creates_action' => ['module' => 'PAS', 'type' => 'boolean', 'read' => 'pas.annual_programs.read', 'edit' => 'pas.annual_programs.update',
            'label' => 'Crear una acción correctiva por cada actividad vencida',
            'help' => 'Al cerrar el mes, cada actividad que no se ejecutó genera una acción correctiva para su responsable. Sin activar, solo se avisa.'],
        'iso_record_evidence_max_age_months' => ['module' => 'ISO', 'type' => 'integer', 'min' => 1, 'max' => 120, 'unit' => 'meses',
            'read' => 'iso.iso_evidences.read', 'edit' => 'iso.iso_evidences.update',
            'label' => 'Meses tras los que una evidencia de registro queda obsoleta',
            'help' => 'Una evidencia que apunta a un registro (no a un documento) sin revisarse en estos meses deja la cláusula «por revisar». Sin valor, solo quedan obsoletas las evidencias de documentos obsoletos o archivados.'],
        'amb_waste_categories' => ['module' => 'AMB', 'type' => 'list', 'max_items' => 100, 'read' => 'amb.waste_records.read', 'edit' => 'amb.environmental_aspects.update',
            'label' => 'Categorías de residuo',
            'help' => 'La categoría del registro de residuos se elige de esta lista. Sin lista, la categoría se escribe libremente.'],
        'rvd_review_kpis' => ['module' => 'RVD', 'type' => 'kpi_list', 'read' => 'rvd.management_reviews.read', 'edit' => 'rvd.management_reviews.update',
            'label' => 'Indicadores que entran en la revisión por la dirección',
            'help' => 'Al iniciar una revisión se guarda la foto de estos indicadores del tablero. Sin selección, la revisión lleva solo sus entradas fijas (estadísticas, eventos, auditorías, acciones, objetivos, cambios legales y comité).'],
        'signature_request_ttl_days' => ['module' => 'FIR', 'type' => 'integer', 'min' => 1, 'max' => 365, 'unit' => 'días',
            'read' => 'fir.signature_requests.read', 'edit' => 'fir.signature_requests.update',
            'label' => 'Días que dura una solicitud de firma',
            'help' => 'Si quien pide la firma no indica otro plazo, la solicitud vence a los días indicados; vencida no se puede firmar y hay que volver a pedirla. Sin valor, la solicitud no vence sola.'],
        'reauth_ttl_minutes' => ['module' => 'USR', 'type' => 'integer', 'min' => 1, 'max' => 120, 'unit' => 'minutos',
            'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Minutos que dura la clave médica',
            'help' => 'Después de escribir la clave médica (o el PIN del trabajador), los datos de salud se pueden ver durante estos minutos; luego se vuelve a pedir. Sin valor, rige el valor del servidor (15 minutos).'],
        'refund_second_approval' => ['module' => 'VTA', 'type' => 'boolean', 'read' => 'vta.orders.read', 'edit' => 'vta.orders.update',
            'label' => 'El reembolso lo confirma otra persona',
            'help' => 'Quien registra el reembolso deja la solicitud y otra persona con permiso de ventas la confirma (recién ahí se devuelve el dinero) o la rechaza con motivo. Sin activar, el reembolso se ejecuta al registrarlo.'],
        // «server»: sin valor propio ni general rige el del servidor (config).
        'idle_minutes' => ['module' => 'USR', 'type' => 'integer', 'min' => 5, 'max' => 120, 'unit' => 'minutos', 'general' => null, 'server' => 'escudo.auth.idle_minutes',
            'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Minutos sin uso para cerrar la sesión',
            'help' => 'Si nadie usa el sistema durante estos minutos, la sesión se cierra y hay que volver a ingresar. Si la persona trabaja en varias empresas, rige el valor más corto. Un minuto antes sale un aviso para seguir trabajando. Sin valor, rige el general de EscudoSST.'],
        'idle_minutes_medical' => ['module' => 'USR', 'type' => 'integer', 'min' => 5, 'max' => 120, 'unit' => 'minutos', 'general' => null, 'server' => 'escudo.auth.idle_minutes_medical',
            'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Minutos sin uso para cerrar la sesión de médicos y personal de salud',
            'help' => 'Para quienes ven datos de salud (médico ocupacional, personal de salud y roles basados en ellos). Sin valor, rige el general de EscudoSST.'],
        'offline_pin_lock_minutes' => ['module' => 'USR', 'type' => 'integer', 'min' => 1, 'max' => 240, 'unit' => 'minutos',
            'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Minutos sin uso para pedir el PIN en la app sin señal',
            'help' => 'Al volver a abrir la app sin señal después de estos minutos sin usarla, pide el PIN de la persona para leer lo guardado en el equipo. Sin valor, rige el predeterminado (15 minutos).'],
        'min_trainings_per_year' => ['module' => 'PCA', 'type' => 'integer', 'min' => 1, 'max' => 52, 'unit' => 'capacitaciones',
            'read' => 'pca.training_programs.read', 'edit' => 'usr.roles.update',
            'label' => 'Capacitaciones mínimas al año en horario de trabajo',
            'help' => 'El programa se envía a aprobación solo si tiene al menos este número de temas marcados «En horario de trabajo». También es la meta anual por trabajador de la matriz de capacitación. Sin valor, rige el predeterminado: 4 (Ley 29783, art. 35).'],
        // ESC-NOT-03 (DA-61): casillas electrónicas oficiales de la empresa.
        'electronic_mailboxes' => ['module' => 'NOT', 'type' => 'list', 'max_items' => 10, 'read' => 'not.notification_rules.read', 'edit' => 'usr.roles.update',
            'label' => 'Casillas electrónicas que revisa la empresa',
            'help' => 'Escribe una por línea, por ejemplo la de SUNAFIL y la del MTPE. Con la lista llena, cada día hábil se recuerda revisarlas. EscudoSST no entra a las casillas. Sin lista, no hay recordatorio.'],
        'mailbox_responsible_user_id' => ['module' => 'NOT', 'type' => 'user', 'read' => 'not.notification_rules.read', 'edit' => 'usr.roles.update',
            'label' => 'Quién revisa las casillas',
            'help' => 'Recibe el recordatorio y registra la revisión. Sin elegir a nadie, le llega al administrador de la cuenta.'],
        'mailbox_reminder_hour' => ['module' => 'NOT', 'type' => 'integer', 'min' => 0, 'max' => 23, 'unit' => 'hora', 'read' => 'not.notification_rules.read', 'edit' => 'usr.roles.update',
            'label' => 'Hora del recordatorio de las casillas',
            'help' => 'Hora de Lima, de 0 a 23. Sin valor, sale a la hora del resumen diario de avisos.'],
        // Con «general»: sin valor propio rige el que el Dueño fijó en Panel › Catálogos globales › Parámetros legales.
        'aul_idle_minutes' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Permanencia real', 'min' => 1, 'max' => 120, 'unit' => 'minutos', 'general' => 5,
            'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Minutos sin actividad para dejar de contar el tiempo de una lección',
            'help' => 'Si el participante deja la lección abierta sin usarla durante estos minutos, ese tiempo no se suma a su permanencia. Al volver a usarla, el tiempo sigue contando.'],
        // ESC-AUL-22: reglas del aula. La evaluación o el curso pueden tener su propio valor (App\Modules\AUL\AulaParams).
        'aul.passing_score_default' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Evaluación', 'min' => 1, 'max' => 100, 'unit' => '%', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Nota mínima para aprobar',
            'help' => 'Rige en los cursos que no tienen su propia nota mínima. Sin valor propio ni general, un curso con evaluación no se puede publicar hasta que se le ponga una.'],
        'aul.quiz_max_attempts' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Evaluación', 'min' => 1, 'max' => 20, 'unit' => 'intentos', 'general' => 3, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Intentos por evaluación',
            'help' => 'Rige en los cursos y evaluaciones que no tienen su propio número. Agotados los intentos, el capacitador puede autorizar otro.'],
        'aul.quiz_attempt_cooldown_hours' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Evaluación', 'min' => 0, 'max' => 720, 'unit' => 'horas', 'general' => 24, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Horas de espera entre un intento y otro',
            'help' => 'Después de desaprobar, la persona espera estas horas antes de volver a intentarlo. Con 0 no espera. Cada evaluación puede tener su propio valor.'],
        'aul.quiz_time_limit_minutes' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Evaluación', 'min' => 1, 'max' => 600, 'unit' => 'minutos', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Tiempo límite de una evaluación',
            'help' => 'Rige en las evaluaciones que no tienen su propio tiempo. Al agotarse se envía lo respondido. Sin valor, no hay límite.'],
        'aul.quiz_random_questions_default' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Evaluación', 'min' => 1, 'max' => 200, 'unit' => 'preguntas', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Preguntas al azar por intento',
            'help' => 'Cantidad con la que nace una evaluación nueva; se puede cambiar en cada una.'],
        'aul.quiz_answers_disclosure' => ['module' => 'AUL', 'type' => 'choice', 'group' => 'Evaluación', 'general' => 'after_pass', 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'options' => ['after_pass' => 'Solo después de aprobar', 'after_attempts_exhausted' => 'Al aprobar o al agotar los intentos', 'never' => 'Nunca'],
            'label' => 'Cuándo se muestra qué respuestas estuvieron bien',
            'help' => 'Rige en las evaluaciones que no tienen su propia elección.'],
        'aul_heartbeat_seconds' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Permanencia real', 'min' => 10, 'max' => 300, 'unit' => 'segundos', 'general' => 30, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Cada cuánto se mide la actividad',
            'help' => 'El aula comprueba con esta frecuencia que la persona sigue usando la lección.'],
        'aul_min_video_pct' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Permanencia real', 'min' => 1, 'max' => 100, 'unit' => '%', 'general' => 90, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Parte del video que hay que ver',
            'help' => 'Porcentaje mínimo para dar por hecha una lección de video que no tiene el suyo.'],
        'aul_inactive_learner_days' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Permanencia real', 'min' => 1, 'max' => 365, 'unit' => 'días', 'general' => 7, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Días sin avanzar para avisar',
            'help' => 'Se avisa al capacitador del curso y al Jefe SST.'],
        'aul.enrollment_start_deadline_days' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Permanencia real', 'min' => 1, 'max' => 365, 'unit' => 'días', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Días para empezar un curso',
            'help' => 'Si la persona no lo empezó en estos días desde que se la matriculó, se avisa. Sin valor, rigen los días sin avanzar.'],
        'aul.certificate_min_hours' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Certificado', 'min' => 1, 'max' => 500, 'unit' => 'horas', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Horas reales mínimas para el certificado',
            'help' => 'El certificado sale solo si la persona acumuló estas horas de uso real, sin pasar de las horas del curso. Sin valor, manda la permanencia que pide cada curso.'],
        'aul.certificate_validity_months_default' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Certificado', 'min' => 1, 'max' => 120, 'unit' => 'meses', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Vigencia del certificado',
            'help' => 'Rige en los cursos que no tienen su propia vigencia. Si una norma del sector fija otra, pon la de la norma en el curso y confírmala con tu especialista en SST. Sin valor, el certificado no vence.'],
        'aul.sequential_progress_default' => ['module' => 'AUL', 'type' => 'boolean', 'group' => 'Cursos nuevos', 'general' => false, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Recorrido en orden',
            'help' => 'Con sí, un curso nuevo nace con las lecciones en orden: cada una se abre al terminar la anterior.'],
        'aul.completion_commitment_default' => ['module' => 'AUL', 'type' => 'boolean', 'group' => 'Cursos nuevos', 'general' => false, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Compromiso de terminar el curso',
            'help' => 'Con sí, un curso nuevo pide aceptar el compromiso antes de empezar.'],
        'aul.trainer_can_enroll_default' => ['module' => 'AUL', 'type' => 'boolean', 'group' => 'Cursos nuevos', 'general' => false, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'El capacitador puede matricular',
            'help' => 'Rige para los capacitadores que no tienen un permiso propio en el curso.'],
        'recommendation_attribution_days' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Recomendaciones', 'min' => 1, 'max' => 365, 'unit' => 'días', 'general' => 30, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Días en que una matrícula cuenta para la recomendación',
            'help' => 'Si la persona se matricula o compra el curso en estos días desde que vio o abrió la recomendación, se cuenta como resultado de ella.'],
        'aul.video_download_allowed' => ['module' => 'AUL', 'type' => 'boolean', 'group' => 'Videos y paquetes', 'general' => false, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Permitir descargar los videos',
            'help' => 'Con sí, el participante puede bajar los videos propios de la empresa. Cada curso puede tener su propia regla. Solo con proveedores que lo permiten.'],
        'aul.scorm_rejected_alert_count' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Videos y paquetes', 'min' => 1, 'max' => 1000, 'unit' => 'guardados', 'general' => 5, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Guardados rechazados de un paquete para avisar',
            'help' => 'Si el avance de un paquete no se guarda estas veces en un curso, se avisa al capacitador; si el curso no tiene, al Jefe SST.'],
        'recommendation_dismiss_cooldown_days' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Recomendaciones', 'min' => 1, 'max' => 730, 'unit' => 'días', 'general' => 90, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Días para volver a recomendar un curso descartado',
            'help' => 'A quien descartó un curso no se le vuelve a recomendar hasta que pasen estos días.'],
        'recommendation_max_messages_per_period' => ['module' => 'AUL', 'type' => 'integer', 'group' => 'Recomendaciones', 'min' => 0, 'max' => 100000, 'unit' => 'mensajes', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Mensajes de recomendación por periodo',
            'help' => 'Tope de correos y mensajes de la empresa en el periodo de cada regla; pasado el tope, la recomendación sale solo dentro del aula. Sin valor, manda el límite de cada regla.'],
        'aul.forum_default_on_new_course' => ['module' => 'AUL', 'type' => 'boolean', 'general' => false, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Crear un foro de consultas en cada curso nuevo',
            'help' => 'Con el ajuste activo, todo curso nuevo nace con el foro «Consultas del curso» abierto. Los cursos que ya existen no cambian.'],
        'aul.forum_moderation_default' => ['module' => 'AUL', 'type' => 'choice', 'general' => 'after', 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'options' => ['after' => 'Se publica y se puede ocultar después', 'before' => 'Cada mensaje espera aprobación', 'none' => 'Sin moderación: solo se oculta lo que reportan'],
            'label' => 'Moderación con la que nace un foro',
            'help' => 'Se puede cambiar en cada foro. Modera el capacitador del curso y, si no tiene, el Jefe SST.'],
        'aul.forum_answer_sla_hours' => ['module' => 'AUL', 'type' => 'integer', 'min' => 1, 'max' => 720, 'unit' => 'horas', 'general' => 48, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Horas para responder una consulta del foro',
            'help' => 'Si pasa este tiempo sin respuesta, se avisa al capacitador y al Jefe SST. Cada foro puede tener su propio plazo.'],
        'aul.forum_edit_window_minutes' => ['module' => 'AUL', 'type' => 'integer', 'min' => 0, 'max' => 1440, 'unit' => 'minutos', 'general' => 15, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Minutos para corregir un mensaje propio del foro',
            'help' => 'Después el mensaje queda fijo. Al corregirlo se guarda el texto original. Con 0 no se puede corregir.'],
        'aul.forum_reports_to_hide' => ['module' => 'AUL', 'type' => 'integer', 'min' => 1, 'max' => 50, 'unit' => 'reportes', 'general' => 3, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Reportes que ocultan un mensaje del foro',
            'help' => 'Cuando esta cantidad de personas reporta el mismo mensaje, se oculta hasta que un moderador decida.'],
        'aul.forum_daily_digest_hour' => ['module' => 'AUL', 'type' => 'integer', 'min' => 0, 'max' => 23, 'unit' => 'hora', 'general' => 8, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Hora del resumen diario de los foros',
            'help' => 'Hora de Lima, de 0 a 23, desde la que sale el resumen a quien eligió recibir un solo aviso al día.'],
        'aul.forum_retention_months' => ['module' => 'AUL', 'type' => 'integer', 'min' => 1, 'max' => 240, 'unit' => 'meses', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Meses que se guarda el texto de los foros archivados',
            'help' => 'Pasados estos meses desde que el foro se archivó con su curso, se quitan el texto y los adjuntos de sus mensajes; quedan las fechas y la cantidad. No se puede deshacer. Sin valor propio ni general, no se quita nada.'],
        'aul.xapi_statement_retention_months' => ['module' => 'AUL', 'type' => 'integer', 'min' => 1, 'max' => 240, 'unit' => 'meses', 'general' => null, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Meses que se guardan las declaraciones xAPI',
            'help' => 'Pasados estos meses desde que se cerró la matrícula, se borra el detalle que enviaron los paquetes cmi5 y xAPI. La nota y el certificado se quedan. No se puede deshacer. Sin valor propio ni general, no se borra nada.'],
        'aul.xapi_forward_to_lrs' => ['module' => 'AUL', 'type' => 'boolean', 'general' => false, 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Una conexión nueva con un LRS nace enviando',
            'help' => 'Solo es el valor inicial. El envío se enciende o se apaga en Aula virtual › Paquetes SCORM › Declaraciones xAPI › Conexión con LRS.'],
        'aul.scorm_completion_source_default' => ['module' => 'AUL', 'type' => 'choice', 'general' => 'both', 'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'options' => ['both' => 'El paquete y el tiempo medido por el aula', 'package' => 'Solo lo que declara el paquete', 'activity_time' => 'Solo el tiempo medido por el aula'],
            'label' => 'Qué da por hecha una lección de paquete SCORM',
            'help' => 'Valor con el que nace cada lección SCORM; se puede cambiar al agregarla.'],
        'training_expiry_notice_days' => ['module' => 'CAP', 'group' => 'Certificado', 'type' => 'integer', 'min' => 1, 'max' => 365, 'unit' => 'días', 'general' => 30,
            'read' => 'usr.roles.read', 'edit' => 'usr.roles.update',
            'label' => 'Días de anticipación para avisar que vence una capacitación',
            'help' => 'Desde estos días antes del vencimiento, la capacitación sale «por vencer» y se avisa al trabajador, a su jefe de área y al Jefe SST.'],
        'kpi:safe_behavior' => ['module' => 'OBS', 'type' => 'kpi_target', 'kpi' => 'safe_behavior', 'read' => 'obs.behavior_observations.read', 'edit' => 'dsh.kpi_definitions.update',
            'label' => 'Meta del indicador «% de comportamiento seguro»',
            'help' => '% seguro = comportamientos seguros ÷ comportamientos observados. Verde desde el primer valor; ámbar desde el segundo; debajo, rojo. Sin meta, el tablero lo muestra sin color.'],
        'kpi:risst_delivered' => ['module' => 'RIS', 'type' => 'kpi_target', 'kpi' => 'risst_delivered', 'read' => 'ris.risst_deliveries.read', 'edit' => 'dsh.kpi_definitions.update',
            'label' => 'Meta del indicador «% RISST entregado»',
            'help' => 'Trabajadores activos con la entrega firmada de la versión vigente del RISST ÷ trabajadores activos. Verde desde el primer valor; ámbar desde el segundo; debajo, rojo. Sin meta, el tablero lo muestra sin color.'],
    ];

    /** @return list<array<string, mixed>> ajustes del módulo que el rol puede ver, con su valor actual. */
    public static function forModule(string $module): array
    {
        $perms = Permissions::effective();
        $out = [];
        foreach (self::DEFS as $key => $d) {
            if ($d['module'] !== $module || ! in_array($d['read'], $perms, true)) {
                continue;
            }
            $item = ['key' => $key, 'type' => $d['type'], 'label' => $d['label'], 'help' => $d['help'], 'unit' => $d['unit'] ?? null, 'group' => $d['group'] ?? null,
                'min' => $d['min'] ?? null, 'max' => $d['max'] ?? null, 'can_edit' => in_array($d['edit'], $perms, true)];
            if ($d['type'] === 'kpi_target') {
                $k = self::kpi($d['kpi']);
                $item['value'] = $k && $k->company_id && $k->green_threshold !== null
                    ? ['green' => (float) $k->green_threshold, 'amber' => $k->amber_threshold === null ? null : (float) $k->amber_threshold] : null;
                $item['direction'] = $k->direction ?? 'higher_better';
            } else {
                $item['value'] = self::value($key);
                $item['general'] = array_key_exists('general', $d) ? self::general($key, $d) : null;
                if ($d['type'] === 'choice') {
                    $item['options'] = array_map(fn ($code, $name) => ['code' => $code, 'name' => $name], array_keys($d['options']), array_values($d['options']));
                }
                if ($d['type'] === 'user') {
                    $item['options'] = array_map(fn ($r) => ['code' => $r->id, 'name' => $r->full_name], self::members());
                }
                if ($d['type'] === 'kpi_list') {
                    $item['options'] = array_map(fn ($r) => ['code' => $r->code, 'name' => $r->name],
                        DB::select('select distinct on (code) code, name from kpi_definitions where deleted_at is null and is_active order by code, company_id nulls last'));
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @return list<object> personas activas de la empresa, sin trabajadores ni sesiones de soporte */
    private static function members(): array
    {
        return DB::select("select distinct u.id, u.full_name from memberships m join users u on u.id = m.user_id join roles r on r.id = m.role_id
                            where m.company_id = ? and m.status = 'active' and m.deleted_at is null and not m.is_support_session
                              and coalesce(r.base_role_code, r.code) not in ('worker', 'external_learner', 'contractor_admin', 'external_auditor') order by u.full_name", [app(CompanyContext::class)->companyId]);
    }

    /** Valor que rige en la empresa activa y de dónde viene. @return array{value: mixed, origin: 'company'|'platform'|'none'} */
    public static function effective(string $key): array
    {
        $d = self::DEFS[$key];
        $company = app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId : DB::selectOne("select nullif(current_setting('app.company_id', true), '') as c")->c;
        if (($own = self::value($key, $company)) !== null) {
            return ['value' => $own, 'origin' => 'company'];
        }
        $general = array_key_exists('general', $d) ? self::general($key, $d) : null;

        return ['value' => $general, 'origin' => $general === null ? 'none' : 'platform'];
    }

    /** Valor general que rige en la plataforma (con el del servidor de respaldo, si el ajuste lo tiene). */
    public static function platformValue(string $key): int|bool|string|null
    {
        return self::general($key, self::DEFS[$key]);
    }

    /** Valor general de la plataforma, sin mirar el propio de la empresa. */
    private static function general(string $key, array $d): int|bool|string|null
    {
        $v = DB::selectOne('select value from legal_parameters where key = ? and company_id is null and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by valid_from desc limit 1', [$key])?->value;

        return match ($d['type']) {
            'boolean' => filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $d['general'],
            'choice' => isset($d['options'][(string) $v]) ? $v : $d['general'],
            default => is_numeric($v) ? (int) $v : (isset($d['server']) ? (int) config($d['server']) : $d['general']),
        };
    }

    /** Valor propio de la empresa activa, o de $company (revisión diaria); null si no lo fijó. bool | int | list<string>. */
    public static function value(string $key, ?string $company = null): mixed
    {
        $d = self::DEFS[$key] ?? null;
        $company ??= app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId : null;
        if (! $d || ! $company) {
            return null;
        }
        $raw = DB::selectOne(
            'select value from legal_parameters where key = ? and company_id = ? and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by valid_from desc limit 1',
            [$key, $company]
        )?->value;
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        return match ($d['type']) {
            'boolean' => filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'integer' => preg_match('/^\d+$/', trim($raw)) ? (int) $raw : null,
            'choice' => isset($d['options'][trim($raw)]) ? trim($raw) : null,
            'user' => trim($raw),
            default => is_array($l = json_decode($raw, true)) ? array_values(array_map('strval', $l)) : null,
        };
    }

    /** Fija (o borra, con null) el valor de la empresa activa. Valida, guarda con vigencia desde hoy y lo anota en la bitácora. */
    public static function set(string $key, mixed $value): mixed
    {
        $d = self::DEFS[$key] ?? throw ApiProblem::notFound('Ese ajuste no existe.');
        if (! in_array($d['edit'], Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no puede cambiar este ajuste.');
        }
        $before = $d['type'] === 'kpi_target' ? self::forKpi($d['kpi']) : self::value($key);
        $after = $d['type'] === 'kpi_target' ? self::setKpiTarget($d['kpi'], $value) : self::store($key, $d, self::normalize($key, $d, $value));
        self::audit($d['module'], $key, $before, $after);

        return $after;
    }

    private static function normalize(string $key, array $d, mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === []) {
            return null;
        }
        $fail = fn (string $m) => throw new ApiProblem(422, 'validation_failed', 'Revisa el valor', $m, ['errors' => ['value' => [$m]]]);

        return match ($d['type']) {
            'choice' => is_string($v) && isset($d['options'][$v]) ? $v : $fail('Elige una opción de la lista.'),
            'user' => is_string($v) && in_array($v, array_column(self::members(), 'id'), true) ? $v : $fail('Elige a una persona activa de la empresa.'),
            'boolean' => is_bool($v) ? ($v ? 'true' : 'false') : $fail('Elige sí o no.'),
            'integer' => is_numeric($v) && (int) $v == $v && (int) $v >= ($d['min'] ?? 0) && (int) $v <= ($d['max'] ?? PHP_INT_MAX)
                ? (string) (int) $v : $fail('Escribe un número entero entre '.($d['min'] ?? 0).' y '.($d['max'] ?? '…').'.'),
            'list', 'kpi_list' => (function () use ($v, $d, $fail) {
                if (! is_array($v) || ! array_is_list($v)) {
                    $fail('Envía una lista.');
                }
                $items = array_values(array_unique(array_filter(array_map(fn ($x) => is_string($x) ? trim($x) : '', $v), fn ($x) => $x !== '')));
                if (count($items) > ($d['max_items'] ?? 50) || array_filter($items, fn ($x) => mb_strlen($x) > 120)) {
                    $fail('La lista es demasiado larga.');
                }
                if ($d['type'] === 'kpi_list') {
                    $known = array_column(DB::select('select distinct code from kpi_definitions where deleted_at is null and is_active'), 'code');
                    if (array_diff($items, $known)) {
                        $fail('Elige indicadores del tablero.');
                    }
                }

                return $items ? json_encode($items, JSON_UNESCAPED_UNICODE) : null;
            })(),
            default => $fail('Ajuste no válido.'),
        };
    }

    /** Guarda el valor de la empresa desde hoy; el anterior queda vigente hasta ayer (o se corrige si es del mismo día). */
    private static function store(string $key, array $d, ?string $value): mixed
    {
        $company = app(CompanyContext::class)->companyId;
        $uid = auth()->id() ? (string) auth()->id() : null;
        DB::update('update legal_parameters set valid_to = current_date - 1, updated_by = ? where key = ? and company_id = ? and deleted_at is null and valid_to is null and valid_from < current_date',
            [$uid, $key, $company]);
        if ($value === null) {
            DB::update('update legal_parameters set deleted_at = now(), updated_by = ? where key = ? and company_id = ? and valid_from >= current_date and deleted_at is null', [$uid, $key, $company]);

            return null;
        }
        $type = ['boolean' => 'boolean', 'integer' => 'integer', 'choice' => 'text', 'user' => 'text'][$d['type']] ?? 'json';
        if (DB::update('update legal_parameters set value = ?, deleted_at = null, valid_to = null, updated_by = ? where key = ? and company_id = ? and valid_from = current_date',
            [$value, $uid, $key, $company]) === 0) {
            DB::insert("insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm, created_by)
                        values (?, ?, ?, ?, ?, ?, 'Empresa', current_date, false, ?)", [$company, $key, $value, $type, $d['unit'] ?? null, $d['label'], $uid]);
        }

        return self::value($key);
    }

    private static function kpi(string $code): ?object
    {
        return DB::selectOne('select * from kpi_definitions where code = ? and deleted_at is null order by company_id nulls last limit 1', [$code]);
    }

    /** @return array{green: float, amber: float|null}|null meta propia de la empresa. */
    private static function forKpi(string $code): ?array
    {
        $k = self::kpi($code);

        return $k && $k->company_id && $k->green_threshold !== null ? ['green' => (float) $k->green_threshold, 'amber' => $k->amber_threshold === null ? null : (float) $k->amber_threshold] : null;
    }

    /** Meta de la empresa para un indicador: copia la definición global con sus umbrales (o la quita, con null). */
    private static function setKpiTarget(string $code, mixed $v): ?array
    {
        $company = app(CompanyContext::class)->companyId;
        $uid = auth()->id() ? (string) auth()->id() : null;
        $g = DB::selectOne('select * from kpi_definitions where code = ? and company_id is null and deleted_at is null', [$code]) ?? throw ApiProblem::notFound('Ese indicador no existe.');
        if ($v === null || $v === []) {
            // Un indicador que la empresa desactivó en el catálogo sigue desactivado: solo pierde su meta.
            DB::update('update kpi_definitions set green_threshold = null, amber_threshold = null, updated_by = ? where code = ? and company_id = ? and not is_active and deleted_at is null', [$uid, $code, $company]);
            DB::update('update kpi_definitions set deleted_at = now(), updated_by = ? where is_active and code = ? and company_id = ? and deleted_at is null', [$uid, $code, $company]);

            return null;
        }
        $fail = fn (string $f, string $m) => throw new ApiProblem(422, 'validation_failed', 'Revisa la meta', $m, ['errors' => [$f => [$m]]]);
        if (! is_array($v) || ! isset($v['green']) || ! is_numeric($v['green'])) {
            $fail('green', 'Escribe el valor desde el que el indicador está en verde.');
        }
        $green = (float) $v['green'];
        $amber = isset($v['amber']) && $v['amber'] !== '' && $v['amber'] !== null ? (is_numeric($v['amber']) ? (float) $v['amber'] : $fail('amber', 'El valor ámbar debe ser un número.')) : null;
        if ($g->unit === '%' && ($green < 0 || $green > 100 || ($amber !== null && ($amber < 0 || $amber > 100)))) {
            $fail('green', 'Los valores van de 0 a 100 %.');
        }
        if ($amber !== null && ($g->direction === 'lower_better' ? $amber < $green : $amber > $green)) {
            $fail('amber', $g->direction === 'lower_better' ? 'El ámbar no puede ser menor que el verde.' : 'El ámbar no puede ser mayor que el verde.');
        }
        // Clave única (empresa, código) también con la fila borrada: se reactiva en lugar de insertar otra.
        if (DB::update('update kpi_definitions set green_threshold = ?, amber_threshold = ?, deleted_at = null, updated_by = ? where code = ? and company_id = ?',
            [$green, $amber, $uid, $code, $company]) === 0) {
            DB::insert('insert into kpi_definitions (company_id, code, name, description, module_code, formula_key, unit, direction, green_threshold, amber_threshold,
                            granularity, required_feature, legal_parameter_key, is_active, created_by)
                        values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$company, $code, $g->name, $g->description, $g->module_code, $g->formula_key, $g->unit, $g->direction, $green, $amber,
                    $g->granularity, $g->required_feature, $g->legal_parameter_key, $g->is_active, $uid]);
        }

        return ['green' => $green, 'amber' => $amber];
    }

    private static function audit(string $module, string $key, mixed $before, mixed $after): void
    {
        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
             values (?, ?, ?, 'user', 'company_setting_changed', ?, 'legal_parameters', null, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, auth()->id() ? (string) auth()->id() : null, $ctx->roleCode, $module,
                json_encode(['key' => $key, 'before' => $before, 'after' => $after], JSON_UNESCAPED_UNICODE), request()->ip(), mb_substr((string) request()->userAgent(), 0, 300)]
        );
    }
}
