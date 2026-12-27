<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Http\ApiProblem;
use App\Core\Support\Xlsx;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\AUL\Forum\Forums;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Probar un paquete y seguir su ejecución (SCR-AUL-24), para el personal del aula:
 *  POST /aul/admin/scorm/{id}/preview {origin, part?}              abrirlo sin guardar nada
 *  GET  /aul/admin/scorm/{id}/tracking                             por participante y parte: estado, nota, tiempos y envíos rechazados
 *  GET  /aul/admin/scorm/{id}/tracking.xlsx                        lo mismo en Excel
 *  POST /aul/admin/scorm/tracking/{enrollment}/{lesson}/reset      que el participante empiece un intento nuevo
 */
class TrackingController extends Controller
{
    public function preview(Request $request, string $id): JsonResponse
    {
        $p = $this->package($id);
        if ($p->status === 'error') {
            throw new ApiProblem(409, 'conflict', 'Paquete con errores', 'Ese paquete tiene errores y no se puede abrir.');
        }
        $d = $request->validate(['origin' => ['required', 'string', 'max:200'], 'part' => ['nullable', 'string', 'max:200']]);
        $scos = Runtime::scos($p);
        $part = array_values(array_filter($scos, fn ($s) => $s['id'] === ($d['part'] ?? $scos[0]['id'])))[0] ?? throw ApiProblem::notFound('Esa parte no existe en el paquete.');

        $url = Runtime::contentUrl($p, $d['origin']);

        return response()->json(['data' => ['url' => $url, 'href' => RunLink::href($p, $part, $url), 'title' => $part['title'], 'standard' => $p->standard, 'part' => $part['id'], 'attempt' => 1,
            'cmi' => Runtime::cmi($p, Runtime::blank()), 'parts' => array_map(fn ($s) => ['id' => $s['id'], 'title' => $s['title']], $scos)]]);
    }

    public function index(string $id): JsonResponse
    {
        $p = $this->package($id);

        return response()->json(['data' => $this->rows($p), 'meta' => ['title' => $p->title, 'can_reset' => ForumAccess::has('scorm_tracking.update')]]);
    }

    public function xlsx(string $id): Response
    {
        $p = $this->package($id);
        $status = ['pending' => 'Sin empezar', 'started' => 'En curso', 'done' => 'Completado', 'failed' => 'Desaprobado'];
        $at = fn (?string $v) => $v === null ? '' : Carbon::parse($v)->timezone('America/Lima')->format('d/m/Y H:i');
        $out = [["Seguimiento del paquete «{$p->title}» · versión {$p->package_version}"], ['El tiempo del paquete es el que él declara y no acredita horas: las horas salen del tiempo medido por el aula.'], [],
            ['Participante', 'Curso', 'Lección', 'Parte', 'Intento', 'Intento vigente', 'Estado', 'Nota', 'Nota máxima', 'Avance (%)', 'Minutos medidos por el aula', 'Minutos según el paquete', 'Guardados', 'Rechazados', 'Motivo de los rechazos', 'Último guardado', 'Completado']];
        $rows = $this->rows($p, 20000);
        foreach ($rows as $r) {
            $out[] = [$r['person'], $r['course'], $r['lesson'], $r['part'], $r['attempt'], $r['is_current'] ? 'Sí' : 'No', $status[$r['status']] ?? $r['status'], $r['score'] ?? '', $r['score_max'] ?? '', $r['progress'] ?? '',
                round($r['measured_seconds'] / 60, 1), round($r['declared_seconds'] / 60, 1), $r['commits'] - $r['rejected'], $r['rejected'], implode('; ', array_map(fn ($x) => "{$x['text']} ({$x['count']})", $r['rejected_reasons'])),
                $at($r['last_commit_at']), $at($r['completed_at'])];
        }
        if ($rows === []) {
            $out[] = ['Todavía nadie abrió este paquete en un curso'];
        }

        return response(Xlsx::build('Seguimiento', $out, 4), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="seguimiento-'.(Str::slug(mb_substr($p->title, 0, 60)) ?: 'paquete').'.xlsx"']);
    }

    /** @return list<array<string, mixed>> */
    private function rows(object $p, int $limit = 1000): array
    {
        [$mine, $bind] = ForumAccess::staffCourses('c.id');
        $rows = DB::select(
            "select t.*, c.title as course, l.title as lesson, coalesce(nullif(concat_ws(' ', w.first_name, w.paternal_last_name, w.maternal_last_name), ''), nullif(concat_ws(' ', x.first_name, x.last_name), ''), u.full_name) as person,
                    (select coalesce(sum(s.active_seconds), 0) from learning_activity_sessions s where s.enrollment_id = t.enrollment_id and s.lesson_id = t.lesson_id and s.deleted_at is null)::int as measured,
                    t.attempt_number = (select max(attempt_number) from scorm_tracking y where y.enrollment_id = t.enrollment_id and y.lesson_id = t.lesson_id and y.deleted_at is null) as is_current
               from scorm_tracking t join course_enrollments e on e.id = t.enrollment_id and e.deleted_at is null join courses c on c.id = e.course_id and c.deleted_at is null join course_lessons l on l.id = t.lesson_id
               left join workers w on w.id = e.worker_id left join external_learners x on x.id = e.external_learner_id left join users u on u.id = e.user_id
              where t.scorm_package_id = ? and t.deleted_at is null{$mine} order by person, c.title, t.attempt_number desc, t.created_at limit {$limit}", [$p->id, ...$bind]);
        $titles = array_column(Runtime::scos($p), 'title', 'id');

        return array_map(fn ($t) => ['id' => $t->id, 'enrollment_id' => $t->enrollment_id, 'lesson_id' => $t->lesson_id, 'person' => $t->person, 'course' => $t->course, 'lesson' => $t->lesson,
            'part' => $titles[$t->sco_identifier] ?? $t->sco_identifier, 'attempt' => (int) $t->attempt_number, 'is_current' => (bool) $t->is_current, 'status' => Runtime::state($p, $t),
            'score' => $t->score_raw !== null ? (float) $t->score_raw : ($t->score_scaled !== null ? round((float) $t->score_scaled * 100, 2) : null), 'score_max' => $t->score_raw !== null ? ($t->score_max !== null ? (float) $t->score_max : null) : ($t->score_scaled !== null ? 100 : null),
            'progress' => $t->progress_measure !== null ? round((float) $t->progress_measure * 100) : null, 'location' => $t->location, 'declared_seconds' => (int) $t->declared_total_time_seconds + (int) $t->declared_session_time_seconds,
            'measured_seconds' => (int) $t->measured, 'commits' => (int) $t->commits_count, 'rejected' => (int) $t->rejected_commits_count, 'rejected_reasons' => self::reasons($t),
            'last_commit_at' => $t->last_commit_at, 'completed_at' => $t->completed_at], $rows);
    }

    /** @return list<array{text: string, count: int}> los rechazos de antes de guardar el motivo salen como «Sin motivo registrado» */
    private static function reasons(object $t): array
    {
        $by = array_map('intval', json_decode($t->rejected_reasons ?? '{}', true) ?: []);
        $out = array_map(fn ($k, $n) => ['text' => Runtime::REASONS[$k] ?? $k, 'count' => $n], array_keys($by), array_values($by));
        $rest = (int) $t->rejected_commits_count - array_sum($by);

        return $rest > 0 ? [...$out, ['text' => 'Sin motivo registrado', 'count' => $rest]] : $out;
    }

    public function reset(Request $request, string $enrollment, string $lesson): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], ['reason.required' => 'Escribe el motivo.', 'reason.min' => 'Explica un poco más el motivo.']);
        [$mine, $bind] = ForumAccess::staffCourses('e.course_id');
        $e = DB::selectOne("select e.* from course_enrollments e where e.id = ? and e.deleted_at is null{$mine} for update", [$enrollment, ...$bind]) ?? throw ApiProblem::notFound('La matrícula no existe.');
        $l = DB::selectOne("select * from course_lessons where id = ? and course_id = ? and lesson_type = 'scorm' and deleted_at is null", [$lesson, $e->course_id]) ?? throw ApiProblem::notFound('La lección no existe.');
        if ($e->status === 'completed') {
            throw new ApiProblem(409, 'conflict', 'Curso completado', 'El participante ya completó el curso: su registro no se reinicia.');
        }
        $attempt = Runtime::restart($e, $l);
        Forums::audit('aul.scorm_attempt_reset', 'scorm_tracking', $e->id, ['lesson' => $l->title, 'attempt' => $attempt, 'reason' => trim($d['reason'])]);

        return response()->json(['data' => ['attempt' => $attempt]]);
    }

    private function package(string $id): object
    {
        ForumAccess::staffCourses('x');

        return DB::selectOne('select * from scorm_packages where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El paquete no existe o es de otra empresa.');
    }
}
