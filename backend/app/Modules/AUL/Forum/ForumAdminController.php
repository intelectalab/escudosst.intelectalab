<?php

namespace App\Modules\AUL\Forum;

use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Http\Controllers\Controller;
use App\Modules\AUL\TrainerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gestión de los foros (SCR-AUL-27 y SCR-AUL-29, ESC-AUL-32, 34 y 35). El capacitador solo ve los de sus cursos.
 *  GET    /aul/admin/forums?course_id=        foros con su configuración, temas, mensajes y último movimiento
 *  POST   /aul/admin/courses/{id}/forums      crear
 *  PUT    /aul/admin/forums/{id}              cambiar
 *  POST   /aul/admin/forums/{id}/status       {status: open|closed|archived}
 *  DELETE /aul/admin/forums/{id}              solo sin temas y sin lección
 *  GET    /aul/admin/forums/unanswered        consultas sin responder, primero las que vencen antes
 *  GET    /aul/admin/forums/moderation        por aprobar, reportados y retirados
 *  GET    /aul/admin/reports/forums[.xlsx]    actividad del foro por curso y participación por área y cargo (M-AUL §11)
 */
class ForumAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate(['course_id' => ['nullable', 'uuid']]);
        [$sql, $bind] = ForumAccess::staffCourses('f.course_id');
        if (! empty($d['course_id'])) {
            $sql .= ' and f.course_id = ?';
            $bind[] = $d['course_id'];
        }
        $rows = DB::select("select f.*, c.title as course_title, c.code as course_code, c.status as course_status, l.title as lesson_title, l.is_required as lesson_required,
                                   (select count(*) from forum_posts p where p.forum_id = f.id and p.moderation_status = 'pending' and p.deleted_at is null) as pending
                              from course_forums f join courses c on c.id = f.course_id and c.deleted_at is null left join course_lessons l on l.id = f.lesson_id and l.deleted_at is null
                             where f.deleted_at is null{$sql} order by c.title, f.created_at", $bind);
        foreach ($rows as $f) {
            unset($f->company_id, $f->created_by, $f->updated_by, $f->deleted_at);
            $f->sla_hours = Forums::slaHours($f);
        }

        return response()->json(['data' => $rows, 'meta' => ['defaults' => ['moderation' => Forums::moderationDefault(), 'answer_sla_hours' => (int) LegalParams::number('aul.forum_answer_sla_hours', 48)],
            'can' => ['create' => ForumAccess::has('course_forums.create'), 'close' => ForumAccess::has('course_forums.close'), 'delete' => ForumAccess::has('course_forums.delete'),
                'moderate' => ForumAccess::has('forum_posts.approve'), 'export' => ForumAccess::has('forum_posts.export')]]]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $this->course($id);
        $v = $this->values($request, true);
        $fid = DB::transaction(function () use ($id, $v) {
            DB::selectOne('select id from courses where id = ? for update', [$id]);   // el código del foro no se repite

            return Forums::create($id, $v);
        });
        Forums::audit('aul.forum_created', 'course_forums', $fid, ['title' => $v['title'], 'moderation' => $v['moderation'] ?? Forums::moderationDefault()]);

        return response()->json(['data' => ['id' => $fid]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $f = $this->forum($id);
        if ($f->status === 'archived') {
            throw new ApiProblem(409, 'conflict', 'Foro archivado', 'Un foro archivado no se cambia.');
        }
        $v = $this->values($request, false);
        $set = $v + ['updated_by' => ForumAccess::me()];
        DB::update('update course_forums set '.implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($set))).' where id = ?',
            [...array_map(fn ($x) => is_bool($x) ? ($x ? 'true' : 'false') : $x, array_values($set)), $f->id]);
        Forums::audit('aul.forum_updated', 'course_forums', $f->id, ['before' => array_intersect_key((array) $f, $v), 'after' => $v]);

        return response()->json(['data' => ['id' => $f->id]]);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $f = $this->forum($id);
        $d = $request->validate(['status' => ['required', 'in:open,closed,archived']]);
        // M-AUL §9: draft → open ↔ closed → archived.
        $ok = ['draft' => ['open'], 'open' => ['closed'], 'closed' => ['open', 'archived'], 'archived' => []][$f->status];
        if (! in_array($d['status'], $ok, true)) {
            throw new ApiProblem(409, 'conflict', 'No se puede', $f->status === 'archived' ? 'El foro está archivado: ya no cambia.' : 'Primero cierra el foro y luego archívalo.');
        }
        DB::update('update course_forums set status = ?, archived_at = case when ? then now() end, updated_by = ? where id = ?', [$d['status'], $d['status'] === 'archived' ? 'true' : 'false', ForumAccess::me(), $f->id]);
        Forums::audit('aul.forum_status', 'course_forums', $f->id, ['from' => $f->status, 'to' => $d['status']]);

        return response()->json(['data' => ['id' => $f->id, 'status' => $d['status']]]);
    }

    public function destroy(string $id): JsonResponse
    {
        $f = $this->forum($id);
        if (DB::selectOne('select 1 as ok from forum_threads where forum_id = ? and deleted_at is null', [$f->id])) {
            throw new ApiProblem(409, 'conflict', 'Foro con temas', 'El foro ya tiene temas: ciérralo o archívalo, no se borra.');
        }
        if (DB::selectOne('select 1 as ok from course_lessons where id = ? and deleted_at is null', [$f->lesson_id])) {
            throw new ApiProblem(409, 'conflict', 'Foro de una lección', 'Este foro es una lección del curso: quita primero la lección.');
        }
        DB::update('update course_forums set deleted_at = now(), updated_by = ? where id = ?', [ForumAccess::me(), $f->id]);
        Forums::audit('aul.forum_deleted', 'course_forums', $f->id, ['title' => $f->title]);

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function unanswered(): JsonResponse
    {
        [$sql, $bind] = ForumAccess::staffCourses('f.course_id');
        $sla = max(1, (int) LegalParams::number('aul.forum_answer_sla_hours', 48));
        $rows = DB::select('select t.id, t.title, t.created_at, t.posts_count, f.id as forum_id, f.title as forum_title, c.id as course_id, c.title as course_title,
                                   (select full_name from users u where u.id = t.author_user_id) as author, t.created_at + make_interval(hours => coalesce(f.answer_sla_hours, ?)) as due_at '
            .ForumAlerts::UNANSWERED.$sql.' order by due_at limit 200', [$sla, ...$bind]);

        return response()->json(['data' => array_map(fn ($r) => ['due_at' => Carbon::parse($r->due_at)->toIso8601String(), 'overdue' => strtotime($r->due_at) <= time()] + (array) $r, $rows)]);
    }

    public function moderation(): JsonResponse
    {
        [$sql, $bind] = ForumAccess::staffCourses('f.course_id');
        $rows = DB::select(
            "select p.id, p.body, p.original_body, p.edit_count, p.edited_at, p.created_at, p.moderation_status as status, p.reports_count, p.moderation_reason as reason, p.moderated_at, p.attachment_file_id,
                    fl.original_name as file_name, mu.full_name as moderator, u.full_name as author, p.author_kind, t.id as thread_id, t.title as thread_title, f.id as forum_id, f.title as forum_title, c.title as course_title
               from forum_posts p join forum_threads t on t.id = p.thread_id and t.deleted_at is null join course_forums f on f.id = p.forum_id and f.deleted_at is null join courses c on c.id = f.course_id and c.deleted_at is null
               join users u on u.id = p.author_user_id left join users mu on mu.id = p.moderated_by left join files fl on fl.id = p.attachment_file_id and fl.deleted_at is null
              where p.deleted_at is null{$sql} and (p.moderation_status in ('pending', 'hidden', 'rejected')
                    or exists (select 1 from forum_reports r where r.post_id = p.id and (p.moderated_at is null or r.reported_at > p.moderated_at)))
              order by coalesce(p.moderated_at, p.created_at) desc limit 300", $bind);
        $reports = [];
        if ($rows) {
            foreach (DB::select('select post_id, reason, detail, reported_at from forum_reports where post_id = any(?::uuid[]) order by reported_at', ['{'.implode(',', array_column($rows, 'id')).'}']) as $r) {
                $reports[$r->post_id][] = ['reason' => ForumController::REASONS[$r->reason], 'detail' => $r->detail, 'at' => $r->reported_at];   // sin el nombre de quien reporta
            }
        }
        $out = ['pending' => [], 'reported' => [], 'hidden' => []];
        foreach ($rows as $p) {
            $p->reports = $reports[$p->id] ?? [];
            $out[in_array($p->status, ['hidden', 'rejected'], true) ? 'hidden' : ($p->reports ? 'reported' : 'pending')][] = $p;
        }

        return response()->json(['data' => $out, 'meta' => ['can_moderate' => ForumAccess::has('forum_posts.approve')]]);
    }

    // ------------------------------------------------------------------ Reporte §11

    public function activity(): JsonResponse
    {
        return response()->json(['data' => $this->activityData()]);
    }

    public function activityXlsx(): Response
    {
        $d = $this->activityData();
        $out = [['Actividad de los foros del aula'], ['Consultas: temas abiertos por participantes en foros de consultas. Solo cuentan los mensajes publicados, salvo los moderados y reportados.'], [],
            ['Curso', 'Temas', 'Mensajes', 'Horas hasta la primera respuesta', 'Consultas', 'Respondidas en plazo', 'En plazo (%)', 'Moderados', 'Reportados', 'Participantes', 'Participaron', 'Participación (%)']];
        foreach ($d['courses'] as $r) {
            $out[] = [$r['course'], $r['threads'], $r['posts'], $r['first_answer_hours'] ?? '', $r['questions'], $r['in_sla'], $r['in_sla_pct'] ?? '', $r['moderated'], $r['reported'], $r['enrolled'], $r['participants'], $r['participation_pct'] ?? ''];
        }
        foreach (['area' => 'Área', 'position' => 'Cargo'] as $k => $label) {
            array_push($out, [], ["Participación por {$label}"], [$label, 'Participantes', 'Participaron', 'Participación (%)']);
            foreach ($d['by'][$k] as $r) {
                $out[] = [$r['group'], $r['enrolled'], $r['participants'], $r['pct'] ?? ''];
            }
        }

        return response(Xlsx::build('Foros', $out, 4), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="aula-actividad-foros.xlsx"']);
    }

    private function activityData(): array
    {
        if (! ForumAccess::has('forum_posts.export')) {
            throw ApiProblem::forbidden('Tu rol no ve este reporte.');
        }
        // El reporte es agregado: lo ve quien exporta; el capacitador, solo el de sus cursos.
        [$sql, $bind] = TrainerAccess::isTrainer() ? ForumAccess::staffCourses('f.course_id') : ['', []];
        $sla = max(1, (int) LegalParams::number('aul.forum_answer_sla_hours', 48));
        $pct = fn ($a, $b) => (int) $b > 0 ? round((int) $a * 100 / (int) $b, 1) : null;
        $enrolled = "(select e.*, coalesce(w.user_id, x.user_id, e.user_id) as who, w.current_area_id, w.current_position_id from course_enrollments e left join workers w on w.id = e.worker_id
                         left join external_learners x on x.id = e.external_learner_id where e.deleted_at is null and e.status <> 'cancelled')";
        $took = "exists (select 1 from forum_posts p join course_forums pf on pf.id = p.forum_id where pf.course_id = e.course_id and p.author_user_id = e.who and p.deleted_at is null and p.moderation_status = 'published')";
        $rows = DB::select(
            "select c.id, c.code || ' · ' || c.title as course, sum(f.threads_count) as threads, sum(f.posts_count) as posts,
                    (select round(avg(extract(epoch from (t.first_answer_at - t.created_at)) / 3600)::numeric, 1) from forum_threads t join course_forums x on x.id = t.forum_id
                      where x.course_id = c.id and t.deleted_at is null and t.author_enrollment_id is not null and t.first_answer_at is not null) as first_answer_hours,
                    (select count(*) from ({$this->questions()}) q where q.course_id = c.id and q.settled) as questions, (select count(*) from ({$this->questions()}) q where q.course_id = c.id and q.ok) as in_sla,
                    (select count(*) from forum_posts p join course_forums x on x.id = p.forum_id where x.course_id = c.id and p.moderated_at is not null and p.deleted_at is null) as moderated,
                    (select count(*) from forum_posts p join course_forums x on x.id = p.forum_id where x.course_id = c.id and p.reports_count > 0 and p.deleted_at is null) as reported,
                    (select count(*) from {$enrolled} e where e.course_id = c.id) as enrolled, (select count(*) from {$enrolled} e where e.course_id = c.id and {$took}) as participants
               from course_forums f join courses c on c.id = f.course_id and c.deleted_at is null where f.deleted_at is null{$sql} group by c.id, c.code, c.title order by c.title", [$sla, $sla, $sla, $sla, ...$bind]);
        $by = [];
        foreach (['area' => ['areas', 'current_area_id'], 'position' => ['positions', 'current_position_id']] as $k => [$table, $col]) {
            $by[$k] = array_map(fn ($r) => ['group' => $r->name, 'enrolled' => (int) $r->enrolled, 'participants' => (int) $r->participants, 'pct' => $pct($r->participants, $r->enrolled)], DB::select(
                "select case when e.worker_id is null then 'Participantes externos y de contratistas' else coalesce(g.name, 'Sin dato') end as name, count(*) as enrolled, count(*) filter (where {$took}) as participants
                   from {$enrolled} e left join {$table} g on g.id = e.{$col} where exists (select 1 from course_forums f where f.course_id = e.course_id and f.deleted_at is null{$sql}) group by 1 order by 1", $bind));
        }

        return ['courses' => array_map(fn ($r) => ['course_id' => $r->id, 'course' => $r->course, 'threads' => (int) $r->threads, 'posts' => (int) $r->posts,
            'first_answer_hours' => $r->first_answer_hours === null ? null : (float) $r->first_answer_hours, 'questions' => (int) $r->questions, 'in_sla' => (int) $r->in_sla, 'in_sla_pct' => $pct($r->in_sla, $r->questions),
            'moderated' => (int) $r->moderated, 'reported' => (int) $r->reported, 'enrolled' => (int) $r->enrolled, 'participants' => (int) $r->participants, 'participation_pct' => $pct($r->participants, $r->enrolled)], $rows), 'by' => $by];
    }

    /** Consultas ya respondidas o con el plazo vencido; las que aún están en plazo no se juzgan. */
    private function questions(): string
    {
        return "select x.course_id, (t.first_answer_at is not null or t.created_at + make_interval(hours => coalesce(x.answer_sla_hours, ?)) <= now()) as settled,
                       (t.first_answer_at <= t.created_at + make_interval(hours => coalesce(x.answer_sla_hours, ?))) as ok
                  from forum_threads t join course_forums x on x.id = t.forum_id and x.deleted_at is null and x.forum_type = 'questions'
                 where t.deleted_at is null and t.author_enrollment_id is not null and t.moderation_status = 'published'";
    }

    // ------------------------------------------------------------------ Apoyo

    private function course(string $id): object
    {
        [$sql, $bind] = ForumAccess::staffCourses('c.id');
        $c = Str::isUuid($id) ? DB::selectOne("select c.id, c.status from courses c where c.id = ? and c.deleted_at is null and c.company_id is not null{$sql}", [$id, ...$bind]) : null;
        if (! $c) {
            throw ApiProblem::notFound('El curso no existe, es de otra empresa o no lo tienes asignado.');
        }
        if ($c->status === 'archived') {
            throw new ApiProblem(409, 'conflict', 'Curso archivado', 'Un curso archivado no recibe foros nuevos.');
        }
        TrainerAccess::require($id, 'can_edit_content', 'No tienes permiso para editar los contenidos de este curso.');

        return $c;
    }

    private function forum(string $id): object
    {
        $f = ForumAccess::forum($id, true);
        TrainerAccess::require($f->course_id, 'can_edit_content', 'No tienes permiso para editar los contenidos de este curso.');

        return $f;
    }

    private function values(Request $request, bool $new): array
    {
        $d = $request->validate([
            'title' => [$new ? 'required' : 'sometimes', 'required', 'string', 'min:3', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'forum_type' => ['sometimes', 'in:'.implode(',', Forums::TYPES)],
            'who_can_post' => ['sometimes', 'in:all,trainers_only'],
            'moderation' => ['sometimes', 'in:'.implode(',', Forums::MODERATION)],
            'allow_attachments' => ['sometimes', 'boolean'], 'allow_replies' => ['sometimes', 'boolean'], 'subscribed_by_default' => ['sometimes', 'boolean'],
            'counts_for_completion' => ['sometimes', 'boolean'],
            'min_posts_for_completion' => ['nullable', 'integer', 'min:1', 'max:100'],
            'min_replies_for_completion' => ['nullable', 'integer', 'min:1', 'max:100'],
            'answer_sla_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'opens_at' => ['nullable', 'date'], 'closes_at' => ['nullable', 'date'],
            'status' => $new ? ['sometimes', 'in:draft,open'] : ['prohibited'],
        ], ['title.required' => 'Escribe el nombre del foro.', 'title.min' => 'El nombre es muy corto.']);
        if (! empty($d['counts_for_completion']) && empty($d['min_posts_for_completion'])) {
            throw Forums::invalid('min_posts_for_completion', 'Indica cuántos mensajes se piden para completar.');
        }
        if (($d['min_replies_for_completion'] ?? 0) > ($d['min_posts_for_completion'] ?? PHP_INT_MAX)) {
            throw Forums::invalid('min_replies_for_completion', 'Las respuestas son parte de los mensajes: no pueden ser más que ellos.');
        }
        if (! empty($d['counts_for_completion']) && ($d['who_can_post'] ?? 'all') === 'trainers_only' && ($d['min_replies_for_completion'] ?? 0) < ($d['min_posts_for_completion'] ?? 0)) {
            throw Forums::invalid('min_replies_for_completion', 'Aquí solo abre temas el capacitador: pide la misma cantidad de respuestas que de mensajes.');
        }
        foreach (['opens_at', 'closes_at'] as $k) {
            if (! empty($d[$k])) {
                $d[$k] = Carbon::parse($d[$k], 'America/Lima')->toIso8601String();
            }
        }
        if (! empty($d['opens_at']) && ! empty($d['closes_at']) && strtotime($d['closes_at']) <= strtotime($d['opens_at'])) {
            throw Forums::invalid('closes_at', 'El cierre debe ser después de la apertura.');
        }

        return $d;
    }
}
