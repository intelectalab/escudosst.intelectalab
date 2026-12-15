<?php

namespace App\Modules\AUL;

use Illuminate\Support\Facades\DB;

/**
 * Asistencia acreditada en CAP por una matrícula completada del aula (M-AUL RN-AUL-18, también la completada en Moodle,
 * RN-AUL-22/23): en la capacitación de CAP ligada al curso (trainings.course_id) se usa una sesión virtual del aula por
 * capacitación y en ella una asistencia «virtual» con las horas del curso. Es idempotente por matrícula
 * (training_attendances.idempotency_key = aul-enrollment:<id>): repetir el evento o la sincronización no la duplica.
 * Solo trabajadores propios o de contratistas (el participante externo no está en el registro de capacitación, RN-VTA-20).
 */
final class CapCredit
{
    /** @return string|null id de la asistencia (nueva o la que ya existía), o null si no corresponde */
    public static function attendance(string $enrollmentId): ?string
    {
        $e = DB::selectOne('select id, company_id, course_id, worker_id, contractor_worker_id, completed_at, status, active_seconds_total from course_enrollments where id = ? and deleted_at is null', [$enrollmentId]);
        if (! $e || $e->status !== 'completed' || (! $e->worker_id && ! $e->contractor_worker_id)) {
            return null;
        }
        $key = 'aul-enrollment:'.$e->id;
        $existing = DB::selectOne('select id from training_attendances where idempotency_key = ? and deleted_at is null', [$key]);
        if ($existing) {
            return $existing->id;
        }
        $training = DB::selectOne('select t.id, c.hours from trainings t join courses c on c.id = t.course_id where t.course_id = ? and t.deleted_at is null order by t.created_at limit 1', [$e->course_id]);
        if (! $training) {
            return null;   // el curso no acredita un tema de CAP: solo certificado
        }
        $sessionKey = 'aul-course:'.$e->course_id.':'.$training->id;
        $session = DB::selectOne('select id from training_sessions where idempotency_key = ?', [$sessionKey])?->id;
        if (! $session) {
            $session = DB::selectOne(
                "insert into training_sessions (company_id, training_id, session_number, starts_at, location, status, idempotency_key)
                 values (?, ?, coalesce((select max(session_number) + 1 from training_sessions where training_id = ?), 1), coalesce(?::timestamptz, now()), 'Aula virtual', 'held', ?)
                 on conflict (company_id, idempotency_key) where idempotency_key is not null do update set updated_at = training_sessions.updated_at returning id",
                [$e->company_id, $training->id, $training->id, $e->completed_at, $sessionKey])->id;
        }
        $col = $e->worker_id ? 'worker_id' : 'contractor_worker_id';
        $person = $e->worker_id ?? $e->contractor_worker_id;
        // Ya tenía asistencia en esa sesión (otra matrícula del mismo curso, p. ej. una versión anterior): se reutiliza.
        $same = DB::selectOne("select id from training_attendances where session_id = ? and {$col} = ? and deleted_at is null", [$session, $person]);
        if ($same) {
            return $same->id;
        }

        return DB::selectOne(
            "insert into training_attendances (company_id, session_id, {$col}, attended, check_in_at, check_in_method, hours, idempotency_key, created_by,
                                               source, course_enrollment_id, active_minutes)
             values (?, ?, ?, true, coalesce(?::timestamptz, now()), 'virtual', ?, ?, ?, 'aula', ?, ?) returning id",
            [$e->company_id, $session, $person, $e->completed_at, $training->hours, $key, auth()->id() ? (string) auth()->id() : null,
                $e->id, (int) round(((int) $e->active_seconds_total) / 60)])->id;   // RN-AUL-18 / RN-CAP-04: minutos activos y origen «aula»
    }
}
