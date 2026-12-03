<?php

namespace App\Modules\AUL;

use Illuminate\Support\Facades\DB;

/**
 * M-AUL RN-AUL-17: un curso publicado (o cerrado por una versión nueva) con matriculados no cambia preguntas calificadas, escala ni nota mínima;
 * se crea una nueva versión del curso.
 */
final class ExamLock
{
    public static function courseLocked(string $courseId): bool
    {
        return (bool) DB::selectOne("select 1 as ok from courses c where c.id = ? and c.status in ('published', 'closed') and c.deleted_at is null
                                       and exists (select 1 from course_enrollments e where e.course_id = c.id and e.deleted_at is null and e.status <> 'cancelled')", [$courseId]);
    }

    /** ¿Algún curso bloqueado sortea preguntas de este banco en una de sus evaluaciones? */
    public static function bankLocked(string $bankId): bool
    {
        return (bool) DB::selectOne("select 1 as ok from course_lessons l join courses c on c.id = l.course_id and c.deleted_at is null and c.status in ('published', 'closed')
                                      where l.deleted_at is null and l.lesson_type = 'exam'
                                        and (l.question_bank_id = ?::uuid or jsonb_exists(coalesce(l.exam_config -> 'bank_ids', '[]'::jsonb), ?))
                                        and exists (select 1 from course_enrollments e where e.course_id = c.id and e.deleted_at is null and e.status <> 'cancelled')
                                      limit 1", [$bankId, $bankId]);
    }
}
