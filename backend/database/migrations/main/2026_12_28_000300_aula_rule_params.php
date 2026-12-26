<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL (kit 1.10, ESC-AUL-22): valores generales de las reglas del aula, para que el Dueño los edite en Catálogos y cada
 * empresa pueda poner el suyo. «por_definir» queda sin valor hasta que alguien lo escriba. Los que ya tenían clave propia
 * (inactividad, latido, video mínimo, participante rezagado y aviso de vencimiento) conservan su clave y su valor.
 */
return new class extends Migration
{
    // Los valores generales se escriben por la conexión de plataforma.
    public $withinTransaction = false;

    private const PARAMS = [
        ['aul.passing_score_default', 'por_definir', 'integer', '%', 'P-86 · Nota mínima para aprobar los cursos que no tienen la suya (valor interno)'],
        ['aul.quiz_max_attempts', '3', 'integer', 'intentos', 'P-87 · Intentos por evaluación antes de necesitar la autorización del capacitador (valor interno)'],
        ['aul.quiz_attempt_cooldown_hours', '24', 'integer', 'horas', 'P-88 · Espera entre un intento desaprobado y el siguiente (valor interno)'],
        ['aul.quiz_time_limit_minutes', 'por_definir', 'integer', 'minutos', 'P-89 · Tiempo límite de las evaluaciones que no tienen el suyo (valor interno)'],
        ['aul.quiz_random_questions_default', 'por_definir', 'integer', 'preguntas', 'P-90 · Preguntas que se sortean en una evaluación nueva (valor interno)'],
        ['aul.quiz_answers_disclosure', 'after_pass', 'text', null, 'P-91 · Cuándo se muestra qué respuestas estuvieron bien: after_pass, after_attempts_exhausted o never (valor interno)'],
        ['aul.sequential_progress_default', 'false', 'boolean', null, 'P-97 · Los cursos nuevos nacen con el recorrido en orden (valor interno)'],
        ['aul.completion_commitment_default', 'false', 'boolean', null, 'P-98 · Los cursos nuevos piden el compromiso de terminarlos (valor interno)'],
        ['aul.enrollment_start_deadline_days', 'por_definir', 'integer', 'días', 'P-99 · Días para empezar un curso desde la matrícula (valor interno)'],
        ['aul.certificate_min_hours', 'por_definir', 'integer', 'horas', 'P-101 · Horas reales mínimas para emitir el certificado de un curso (valor interno)'],
        ['aul.certificate_validity_months_default', 'por_definir', 'integer', 'meses', 'P-102 · Vigencia del certificado de los cursos que no tienen la suya (valor interno)'],
        ['aul.trainer_can_enroll_default', 'false', 'boolean', null, 'P-104 · El capacitador puede matricular participantes si no tiene un permiso propio en el curso (valor interno)'],
    ];

    public function up(): void
    {
        foreach (self::PARAMS as [$key, $value, $type, $unit, $desc]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm)
                 select null, ?, ?, ?, ?, ?, 'M-AUL', date '2012-04-25', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ?)",
                [$key, $value, $type, $unit, $desc, $key]);
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from legal_parameters where company_id is null and key = any(?::text[])', ['{'.implode(',', array_column(self::PARAMS, 0)).'}']);
    }
};
