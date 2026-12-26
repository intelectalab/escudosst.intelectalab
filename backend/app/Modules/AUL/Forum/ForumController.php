<?php

namespace App\Modules\AUL\Forum;

use App\Core\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Foros del curso para quien participa y para quien los atiende (SCR-AUL-28 y SCR-AUL-30, ESC-AUL-33 y 34):
 *  GET  /aul/forums/mine                      mis foros (cursos en que estoy matriculado)
 *  GET  /aul/forums/{id}                      el foro con sus temas (al personal, primero las consultas sin responder)
 *  POST /aul/forums/{id}/threads              abrir un tema {title, body, attachment_file_id?}
 *  PUT  /aul/forums/{id}/subscription         {frequency, muted, thread_id?}
 *  GET  /aul/forums/threads/{id}              la conversación
 *  POST /aul/forums/threads/{id}/posts        responder {body, parent_post_id?, attachment_file_id?}
 *  POST /aul/forums/threads/{id}/state        personal: {action: pin|unpin|close|open|move, forum_id?}
 *  PUT  /aul/forums/posts/{id}                corregir mi mensaje dentro de la ventana
 *  POST /aul/forums/posts/{id}/report         reportar {reason, detail?}
 *  POST /aul/forums/posts/{id}/answer         personal: marcar o quitar «respuesta del capacitador»
 *  POST /aul/forums/posts/{id}/moderate       moderador: {decision: approve|reject|hide, reason?}
 *  POST /aul/forums/posts/{id}/redact         moderador: retirar un dato personal de tercero {fragment?, remove_attachment?, reason}
 */
class ForumController extends Controller
{
    private const PER_PAGE = 30;

    public const REASONS = ['offensive' => 'Ofensivo', 'personal_data' => 'Datos personales o de salud', 'off_topic' => 'Fuera de tema', 'spam' => 'Publicidad', 'other' => 'Otro motivo'];

    public function mine(): JsonResponse
    {
        $me = ForumAccess::me();
        $rows = DB::select(
            "select f.*, c.title as course_title, c.status as course_status from course_forums f join courses c on c.id = f.course_id and c.deleted_at is null
              where f.deleted_at is null and f.status <> 'draft' and exists (select 1 from course_enrollments e where e.course_id = f.course_id and e.deleted_at is null and e.status <> 'cancelled'
                    and (e.access_until is null or e.access_until > now()) and ".ForumAccess::MINE.")
              order by f.status = 'archived', f.last_post_at desc nulls last, f.title", ForumAccess::mine());

        return response()->json(['data' => array_map(fn ($f) => $this->card($f) + ['subscription' => $this->subscription($f, null, $me)] + $this->progress($f, $me), $rows)]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $f = ForumAccess::forum($id);
        $me = ForumAccess::me();
        $q = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000'], 'q' => ['nullable', 'string', 'max:100'], 'only' => ['nullable', 'in:unanswered']]);
        $where = 't.forum_id = ? and t.deleted_at is null';
        $bind = [$f->id];
        if (! $f->staff) {
            $where .= " and (t.moderation_status = 'published' or t.author_user_id = ?)";
            $bind[] = $me;
        }
        if (! empty($q['q'])) {
            $where .= ' and t.title ilike ?';
            $bind[] = '%'.addcslashes($q['q'], '%_\\').'%';
        }
        // Consulta de un participante a la que el personal aún no responde (ESC-AUL-34: primero, con el tiempo que queda).
        $waiting = $f->forum_type === 'questions' ? "(t.first_answer_at is null and t.author_enrollment_id is not null and t.status = 'open' and t.moderation_status = 'published')" : 'false';
        if (($q['only'] ?? null) === 'unanswered') {
            $where .= " and {$waiting}";
        }
        $total = (int) DB::selectOne("select count(*) as n from forum_threads t where {$where}", $bind)->n;
        $page = (int) ($q['page'] ?? 1);
        $order = $f->staff ? "t.is_pinned desc, {$waiting} desc, case when {$waiting} then t.created_at end, coalesce(t.last_post_at, t.created_at) desc" : 't.is_pinned desc, coalesce(t.last_post_at, t.created_at) desc';
        $threads = DB::select("select t.*, {$waiting} as waiting, u.full_name as author, lu.full_name as last_author, (select author_kind from forum_posts p where p.thread_id = t.id order by p.created_at, p.id limit 1) as author_kind,
                                      exists (select 1 from forum_posts p where p.thread_id = t.id and p.marked_as_answer_at is not null and p.deleted_at is null) as answered
                                 from forum_threads t join users u on u.id = t.author_user_id left join users lu on lu.id = t.last_post_user_id
                                where {$where} order by {$order} limit ".self::PER_PAGE.' offset '.(($page - 1) * self::PER_PAGE), $bind);

        return response()->json(['data' => [
            'forum' => $this->card($f) + $this->progress($f, $me) + ['description' => $f->description, 'allow_attachments' => (bool) $f->allow_attachments, 'attachment_max_mb' => Forums::attachmentMaxMb(),
                'moderation' => $f->moderation, 'subscription' => $this->subscription($f, null, $me), 'staff' => $f->staff,
                'can' => ['open_thread' => ForumAccess::has('forum_threads.create') && Forums::closedReason($f) === null] + $this->staffCan($f), 'closed_reason' => Forums::closedReason($f)],
            'threads' => array_map(fn ($t) => $this->threadRow($f, $t), $threads),
            'meta' => ['page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'total' => $total],
        ]]);
    }

    public function thread(string $id): JsonResponse
    {
        [$t, $f] = ForumAccess::thread($id);
        $me = ForumAccess::me();
        if ($t->author_user_id !== $me) {
            DB::update('update forum_threads set views_count = views_count + 1 where id = ?', [$t->id]);
        }
        $rows = DB::select('select p.*, u.full_name as author, fl.original_name as file_name, fl.mime_type as file_mime, mu.full_name as moderator,
                                   exists (select 1 from forum_reports r where r.post_id = p.id and r.reported_by = ?) as reported_by_me
                              from forum_posts p join users u on u.id = p.author_user_id left join files fl on fl.id = p.attachment_file_id and fl.deleted_at is null left join users mu on mu.id = p.moderated_by
                             where p.thread_id = ? and p.deleted_at is null order by p.created_at, p.id', [$me, $t->id]);
        $closed = Forums::closedReason($f, $t);
        $limit = Forums::editMinutes() * 60;
        $posts = [];
        foreach ($rows as $i => $p) {
            $visible = $f->staff || $p->moderation_status === 'published' || $p->author_user_id === $me;
            $row = ['id' => $p->id, 'first' => $i === 0, 'created_at' => $p->created_at, 'status' => $visible ? $p->moderation_status : 'hidden'];
            if (! $visible) {
                // RN-AUL-57: el hilo conserva el lugar, sin el texto ni el autor. Lo que aún espera aprobación no se anuncia.
                if ($p->moderation_status === 'hidden' || ((int) $p->reports_count > 0 && $p->moderation_status === 'pending')) {
                    $posts[] = $row + ['removed' => true];
                }

                continue;
            }
            $mine = $p->author_user_id === $me;
            $left = strtotime($p->created_at) + $limit - time();
            $posts[] = $row + ['removed' => false, 'parent_post_id' => $p->parent_post_id, 'author' => $p->anonymized_at ? 'Participante' : $p->author, 'author_kind' => $p->author_kind, 'mine' => $mine, 'body' => $p->body,
                'file' => $p->file_name ? ['id' => $p->attachment_file_id, 'name' => $p->file_name, 'mime' => $p->file_mime] : null,
                'staff_answer' => (bool) $p->is_trainer_answer, 'is_answer' => $p->marked_as_answer_at !== null, 'edited_at' => $p->edited_at,
                'edit_seconds_left' => $mine && $left > 0 && (int) $p->reports_count === 0 && in_array($p->moderation_status, ['published', 'pending'], true) && Forums::closedReason($f, $i === 0 ? null : $t) === null ? $left : 0,
                'reason' => ($mine || $f->staff) ? $p->moderation_reason : null, 'reported_by_me' => (bool) $p->reported_by_me]
                + ($f->staff ? ['original_body' => $p->original_body, 'edit_count' => (int) $p->edit_count, 'reports_count' => (int) $p->reports_count, 'moderator' => $p->moderator, 'moderated_at' => $p->moderated_at] : []);
        }

        return response()->json(['data' => [
            'forum' => ['id' => $f->id, 'title' => $f->title, 'course_id' => $f->course_id, 'course_title' => $f->course_title, 'forum_type' => $f->forum_type, 'moderation' => $f->moderation,
                'allow_attachments' => (bool) $f->allow_attachments, 'attachment_max_mb' => Forums::attachmentMaxMb(), 'staff' => $f->staff],
            'thread' => $this->threadRow($f, $t) + ['subscription' => $this->subscription($f, $t->id, $me)],
            'posts' => $posts,
            'can' => ['reply' => ForumAccess::has('forum_posts.create') && $closed === null, 'report' => ForumAccess::has('forum_reports.create')] + $this->staffCan($f),
            'closed_reason' => $closed,
            'other_forums' => $f->staff ? DB::select("select id, title from course_forums where course_id = ? and id <> ? and status in ('open', 'closed') and deleted_at is null order by title", [$f->course_id, $f->id]) : [],
        ]]);
    }

    public function openThread(Request $request, string $id): JsonResponse
    {
        $f = ForumAccess::forum($id);
        $d = $this->message($request, ['title' => ['required', 'string', 'min:3', 'max:200']]);
        [$tid, $pid] = Forums::openThread($f, $this->clean($d['title'], 'title', 3), $this->clean($d['body']), $d['attachment_file_id'] ?? null);

        return $this->announced($pid, ['id' => $tid]);
    }

    public function reply(Request $request, string $id): JsonResponse
    {
        [$t, $f] = ForumAccess::thread($id);
        $d = $this->message($request, ['parent_post_id' => ['nullable', 'uuid']]);
        $pid = Forums::reply($f, $t, $this->clean($d['body']), $d['parent_post_id'] ?? null, $d['attachment_file_id'] ?? null);

        return $this->announced($pid, ['id' => $pid]);
    }

    public function edit(Request $request, string $id): JsonResponse
    {
        [$p, $t, $f] = ForumAccess::post($id);
        $d = $this->message($request);
        Forums::edit($f, $t, $p, $this->clean($d['body']));
        $status = DB::selectOne('select moderation_status as s from forum_posts where id = ?', [$p->id])->s;
        if ($status === 'pending' && $p->moderation_status === 'published') {
            ForumAlerts::pending($p->id);
        }

        return response()->json(['data' => ['id' => $p->id, 'status' => $status]]);
    }

    public function report(Request $request, string $id): JsonResponse
    {
        [$p] = ForumAccess::post($id);
        $d = $request->validate(['reason' => ['required', 'in:'.implode(',', array_keys(self::REASONS))], 'detail' => ['nullable', 'string', 'max:500', 'required_if:reason,other']],
            ['reason.required' => 'Elige el motivo.', 'reason.in' => 'Elige el motivo.', 'detail.required_if' => 'Cuenta cuál es el motivo.']);
        if ($p->moderation_status !== 'published') {
            throw new ApiProblem(409, 'conflict', 'Ya está en revisión', 'Este mensaje ya está en revisión.');
        }
        $hidden = Forums::report($p, $d['reason'], isset($d['detail']) ? $this->clean($d['detail'], 'detail') : null);
        if ($hidden) {
            ForumAlerts::reported($p->id);
        }

        return response()->json(['data' => ['reported' => true, 'hidden' => $hidden]], 201);
    }

    public function subscribe(Request $request, string $id): JsonResponse
    {
        $f = ForumAccess::forum($id);
        $d = $request->validate(['frequency' => ['required', 'in:instant,daily,none'], 'muted' => ['boolean'], 'thread_id' => ['nullable', 'uuid']], ['frequency.in' => 'Elige cómo quieres recibir los avisos.']);
        $tid = $d['thread_id'] ?? null;
        if ($tid && ! DB::selectOne('select 1 as ok from forum_threads where id = ? and forum_id = ? and deleted_at is null', [$tid, $f->id])) {
            throw ApiProblem::notFound('El tema no es de este foro.');
        }
        if ($tid && $d['frequency'] === 'daily') {
            throw Forums::invalid('frequency', 'El resumen diario es de todo el foro; un tema se sigue al momento o no se sigue.');
        }
        $me = ForumAccess::me();
        DB::insert('insert into forum_subscriptions (company_id, forum_id, thread_id, user_id, scope, frequency, muted, created_by, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    on conflict (company_id, user_id, forum_id, thread_id) where deleted_at is null do update set frequency = excluded.frequency, muted = excluded.muted, updated_by = excluded.updated_by',
            [$f->company_id, $f->id, $tid, $me, $tid ? 'thread' : 'forum', $d['frequency'], ! empty($d['muted']) ? 'true' : 'false', $me, $me]);

        return response()->json(['data' => $this->subscription($f, $tid, $me)]);
    }

    public function state(Request $request, string $id): JsonResponse
    {
        [$t, $f] = ForumAccess::thread($id, true);
        $d = $request->validate(['action' => ['required', 'in:pin,unpin,close,open,move'], 'forum_id' => ['required_if:action,move', 'nullable', 'uuid']], ['forum_id.required_if' => 'Elige a qué foro se mueve.']);
        match ($d['action']) {
            'move' => Forums::move($t, $f, $d['forum_id']),
            'pin', 'unpin' => DB::update('update forum_threads set is_pinned = ?, updated_by = ? where id = ?', [$d['action'] === 'pin' ? 'true' : 'false', ForumAccess::me(), $t->id]),
            default => DB::update('update forum_threads set status = ?, is_locked = ?, updated_by = ? where id = ?', [$d['action'] === 'close' ? 'closed' : 'open', $d['action'] === 'close' ? 'true' : 'false', ForumAccess::me(), $t->id]),
        };
        Forums::audit('aul.forum_thread_'.$d['action'], 'forum_threads', $t->id, ['forum' => $f->title] + (isset($d['forum_id']) ? ['to_forum_id' => $d['forum_id']] : []));

        return response()->json(['data' => ['id' => $t->id, 'action' => $d['action']]]);
    }

    public function answer(string $id): JsonResponse
    {
        [$p, $t] = ForumAccess::post($id, true);

        return response()->json(['data' => ['is_answer' => Forums::markAnswer($p, $t)]]);
    }

    public function moderate(Request $request, string $id): JsonResponse
    {
        [$p, , $f] = ForumAccess::post($id, true);
        $d = $request->validate(['decision' => ['required', 'in:approve,reject,hide'], 'reason' => ['required_unless:decision,approve', 'nullable', 'string', 'min:3', 'max:500']],
            ['reason.required_unless' => 'Escribe el motivo: lo verá el autor del mensaje.', 'reason.min' => 'Escribe el motivo: lo verá el autor del mensaje.']);
        Forums::moderate($f, $p, $d['decision'], $d['decision'] === 'approve' ? null : $this->clean((string) $d['reason'], 'reason', 3));
        ForumAlerts::moderated($p->id);
        if ($d['decision'] === 'approve' && $p->moderated_at === null && (int) $p->reports_count === 0) {
            ForumAlerts::published($p->id);   // recién ahora se ve: se avisa a los suscriptores
        }

        return response()->json(['data' => ['id' => $p->id, 'status' => ['approve' => 'published', 'reject' => 'rejected', 'hide' => 'hidden'][$d['decision']]]]);
    }

    public function redact(Request $request, string $id): JsonResponse
    {
        [$p, $t] = ForumAccess::post($id, true);
        $d = $request->validate(['fragment' => ['nullable', 'string', 'min:2', 'max:1000'], 'remove_attachment' => ['boolean'], 'reason' => ['required', 'string', 'min:3', 'max:300']],
            ['reason.required' => 'Escribe por qué se retira (sin repetir el dato).']);
        if (! empty($d['fragment']) && str_contains($d['reason'], $d['fragment'])) {
            throw Forums::invalid('reason', 'El motivo no debe repetir el dato que se retira: queda en la bitácora.');
        }
        Forums::redact($p, $t, $d['fragment'] ?? null, ! empty($d['remove_attachment']), $d['reason']);

        return response()->json(['data' => ['id' => $p->id]]);
    }

    // ------------------------------------------------------------------ Apoyo

    /** Avisa según cómo nació el mensaje y responde con su estado. */
    private function announced(string $postId, array $data): JsonResponse
    {
        $status = DB::selectOne('select moderation_status as s from forum_posts where id = ?', [$postId])->s;
        $status === 'pending' ? ForumAlerts::pending($postId) : ForumAlerts::published($postId);

        return response()->json(['data' => $data + ['status' => $status]], 201);
    }

    private function message(Request $request, array $more = []): array
    {
        return $request->validate(['body' => ['required', 'string', 'max:5000'], 'attachment_file_id' => ['nullable', 'uuid']] + $more,
            ['body.required' => 'Escribe el mensaje.', 'body.max' => 'El mensaje es demasiado largo: hasta 5000 letras.', 'title.required' => 'Escribe el título del tema.', 'title.min' => 'El título es muy corto.']);
    }

    /** Texto plano: sin etiquetas ejecutables ni caracteres de control; la pantalla lo muestra como texto. */
    private function clean(string $text, string $field = 'body', int $min = 1): string
    {
        $text = trim((string) preg_replace(['/\r\n?/', '/[\x00-\x08\x0B-\x1F\x7F]/u', '/\n{3,}/'], ["\n", '', "\n\n"], $text));
        if (mb_strlen($text) < $min) {
            throw Forums::invalid($field, $field === 'body' ? 'Escribe el mensaje.' : 'Escribe un texto más largo.');
        }

        return $text;
    }

    private function staffCan(object $f): array
    {
        return ['moderate' => $f->staff && ForumAccess::has('forum_posts.approve'), 'manage_threads' => $f->staff && ForumAccess::has('forum_threads.close'),
            'mark_answer' => $f->staff && ForumAccess::has('forum_posts.update')];
    }

    private function card(object $f): array
    {
        return ['id' => $f->id, 'course_id' => $f->course_id, 'course_title' => $f->course_title, 'title' => $f->title, 'forum_type' => $f->forum_type, 'status' => $f->status, 'who_can_post' => $f->who_can_post,
            'threads_count' => (int) $f->threads_count, 'posts_count' => (int) $f->posts_count, 'last_post_at' => $f->last_post_at, 'opens_at' => $f->opens_at, 'closes_at' => $f->closes_at];
    }

    /** Participación mínima y lo que falta (solo si el foro cuenta para completar). */
    private function progress(object $f, string $me): array
    {
        if (! $f->counts_for_completion || ! empty($f->staff)) {
            return ['participation' => null];
        }
        $p = Forums::participation($f, $me);

        return ['participation' => ['min_posts' => $f->min_posts_for_completion, 'min_replies' => $f->min_replies_for_completion, 'posts' => $p['posts'], 'replies' => $p['replies'], 'complete' => $p['complete'],
            'text' => Forums::missingText($p)]];
    }

    /** Suscripción efectiva: la propia del tema o del foro y, si no tiene, la del foro por defecto. */
    private function subscription(object $f, ?string $threadId, string $me): array
    {
        $s = DB::selectOne('select frequency, muted, scope from forum_subscriptions where forum_id = ? and user_id = ? and deleted_at is null and (thread_id is null or thread_id = ?) order by thread_id nulls last limit 1',
            [$f->id, $me, $threadId]);

        return ['frequency' => $s->frequency ?? ($f->subscribed_by_default ? 'instant' : 'none'), 'muted' => (bool) ($s->muted ?? false), 'own' => $s !== null && $s->scope === ($threadId ? 'thread' : 'forum')];
    }

    private function threadRow(object $f, object $t): array
    {
        $row = ['id' => $t->id, 'number' => (int) $t->thread_number, 'title' => $t->title, 'pinned' => (bool) $t->is_pinned, 'closed' => $t->status === 'closed', 'status' => $t->moderation_status,
            'posts_count' => (int) $t->posts_count, 'views_count' => (int) $t->views_count, 'created_at' => $t->created_at, 'last_post_at' => $t->last_post_at, 'first_answer_at' => $t->first_answer_at];
        if (property_exists($t, 'author')) {
            $row += ['author' => $t->author, 'author_kind' => $t->author_kind, 'last_author' => $t->last_author, 'answered' => (bool) $t->answered, 'mine' => $t->author_user_id === ForumAccess::me(),
                'due_at' => $f->staff && $t->waiting ? Carbon::parse($t->created_at)->addHours(Forums::slaHours($f))->toIso8601String() : null];
        }

        return $row;
    }
}
