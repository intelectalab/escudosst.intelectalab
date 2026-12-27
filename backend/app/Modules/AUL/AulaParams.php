<?php

namespace App\Modules\AUL;

use App\Core\Support\CompanySettings;
use Illuminate\Support\Facades\DB;

/**
 * Reglas del aula con su valor efectivo y de dónde viene (ESC-AUL-22): manda lo que fija la evaluación o el curso; si no, el
 * ajuste de la empresa; si no, el valor general de la plataforma. Sin ninguno, la regla está sin definir.
 * Un intento o un curso ya cerrado no se vuelve a evaluar: conserva el resultado y el plazo con que se registró.
 */
final class AulaParams
{
    /** Ajuste → columna del curso que lo reemplaza (null: no se cambia por curso). */
    private const COURSE = [
        'aul.passing_score_default' => 'passing_score', 'aul.quiz_max_attempts' => 'max_attempts', 'aul.quiz_attempt_cooldown_hours' => null, 'aul.quiz_time_limit_minutes' => null,
        'aul.quiz_random_questions_default' => null, 'aul.quiz_answers_disclosure' => null, 'aul_idle_minutes' => null, 'aul_heartbeat_seconds' => null, 'aul_min_video_pct' => null,
        'aul.certificate_min_hours' => null, 'aul.certificate_validity_months_default' => 'certificate_validity_months', 'aul.enrollment_start_deadline_days' => null,
        'aul_inactive_learner_days' => null, 'training_expiry_notice_days' => null, 'aul.video_download_allowed' => 'video_download_allowed', 'aul.scorm_rejected_alert_count' => null,
        'recommendation_attribution_days' => null, 'recommendation_dismiss_cooldown_days' => null, 'recommendation_max_messages_per_period' => null,
    ];

    public static function int(string $key): ?int
    {
        $v = CompanySettings::effective($key)['value'];

        return is_numeric($v) ? (int) $v : null;
    }

    public static function flag(string $key): bool
    {
        return CompanySettings::effective($key)['value'] === true;
    }

    public static function text(string $key): ?string
    {
        $v = CompanySettings::effective($key)['value'];

        return is_string($v) ? $v : null;
    }

    /** Segundos de permanencia real que pide el curso: su porcentaje de las horas y, si emite certificado, las horas mínimas de la empresa. */
    public static function requiredSeconds(?object $c): int
    {
        if (! $c) {
            return 0;
        }
        $pct = $c->min_active_time_pct !== null && $c->hours !== null ? (int) ceil((float) $c->hours * 3600 * (float) $c->min_active_time_pct / 100) : 0;
        $min = ($c->certificate_enabled ?? false) ? (self::int('aul.certificate_min_hours') ?? 0) * 3600 : 0;
        // Las horas mínimas no pueden pedir más que lo que dura el curso.
        if ($c->hours !== null) {
            $min = min($min, (int) round((float) $c->hours * 3600));
        }

        return max($pct, $min);
    }

    /** ¿Tiene nota mínima el curso? La de su escala por letras también cuenta. */
    public static function hasPassing(object $course): bool
    {
        $scale = Grading::scaleOf($course->id);

        return $course->passing_score !== null || ($scale && $scale->scale_type === 'letter' && $scale->passing_label) || self::int('aul.passing_score_default') !== null;
    }

    /** @return list<array{key: string, group: string, label: string, unit: ?string, value: mixed, origin: string}> */
    public static function rows(?string $courseId = null): array
    {
        $c = $courseId ? DB::selectOne('select * from courses where id = ? and deleted_at is null', [$courseId]) : null;
        $out = [];
        foreach (self::COURSE as $key => $column) {
            $d = CompanySettings::DEFS[$key];
            $e = CompanySettings::effective($key);
            if ($c && $column && $c->{$column} !== null) {
                $e = ['value' => $d['type'] === 'boolean' ? (bool) $c->{$column} : (float) $c->{$column}, 'origin' => 'course'];
            }
            $value = $d['type'] === 'choice' && $e['value'] !== null ? $d['options'][$e['value']] : $e['value'];
            $out[] = ['key' => $key, 'group' => $d['group'] ?? 'Otros', 'label' => $d['label'], 'unit' => $d['unit'] ?? null, 'value' => $value, 'origin' => $e['origin'], 'per_course' => $column !== null];
        }

        return $out;
    }
}
