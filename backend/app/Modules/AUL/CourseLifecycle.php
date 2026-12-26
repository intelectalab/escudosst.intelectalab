<?php

namespace App\Modules\AUL;

use Illuminate\Database\ConnectionInterface;

/**
 * M-AUL §9 courses «draft → published → closed → archived»: la versión anterior de un curso queda cerrada al publicarse la
 * nueva (RN-AUL-17) y se archiva cuando ya no le quedan matrículas en curso (sin iniciar o en curso).
 */
final class CourseLifecycle
{
    /** @return int cursos archivados (uno solo si se indica $courseId; si no, todos los cerrados de la empresa en contexto) */
    public static function archiveFinished(ConnectionInterface $db, ?string $courseId = null): int
    {
        $n = $db->update(
            "update courses c set status = 'archived', updated_at = now()
              where c.deleted_at is null and c.status = 'closed'".($courseId ? ' and c.id = ?' : '')."
                and not exists (select 1 from course_enrollments e where e.course_id = c.id and e.deleted_at is null and e.status in ('enrolled', 'in_progress'))",
            $courseId ? [$courseId] : []);
        // M-AUL §9 course_forums: el foro se archiva con su curso.
        $db->update("update course_forums f set status = 'archived', archived_at = now() from courses c where c.id = f.course_id and c.status = 'archived' and f.status <> 'archived' and f.deleted_at is null");

        return $n;
    }
}
