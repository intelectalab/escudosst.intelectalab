<?php

namespace App\Modules\AUL\Forum;

use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Modules\AUL\AulController;
use App\Modules\AUL\Progress;
use App\Modules\DOC\FilesController;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reglas de los foros del curso (M-AUL RN-AUL-54 a 62): publicar con o sin moderación previa, editar dentro de la ventana,
 * reportar, contar solo lo publicado y dar por hecha la lección al llegar a la participación mínima.
 */
final class Forums
{
    public const TYPES = ['questions', 'general', 'announcements', 'activity'];

    public const MODERATION = ['none', 'after', 'before'];

    public static function ofLesson(string $lessonId): ?object
    {
        return DB::selectOne('select * from course_forums where lesson_id = ? and deleted_at is null', [$lessonId]);
    }

    public static function moderationDefault(): string
    {
        $v = LegalParams::text('aul.forum_moderation_default', 'after');

        return in_array($v, self::MODERATION, true) ? $v : 'after';
    }

    public static function slaHours(object $forum): int
    {
        return (int) ($forum->answer_sla_hours ?: max(1, LegalParams::number('aul.forum_answer_sla_hours', 48)));
    }

    public static function editMinutes(): int
    {
        return max(0, (int) LegalParams::number('aul.forum_edit_window_minutes', 15));
    }

    /** Sin valor propio (P-124 por definir) rige el máximo general de archivos. */
    public static function attachmentMaxMb(): int
    {
        return min(FilesController::maxSizeMb(), (int) LegalParams::number('aul.forum_attachment_max_mb', FilesController::maxSizeMb()));
    }

    /** Crea un foro en el curso con el código que sigue. */
    public static function create(string $courseId, array $v): string
    {
        $n = (int) DB::selectOne("select coalesce(max(nullif(regexp_replace(code, '\\D', '', 'g'), '')::int), 0) + 1 as n from course_forums where course_id = ?", [$courseId])->n;
        $v += ['forum_type' => 'questions', 'who_can_post' => 'all', 'moderation' => self::moderationDefault(), 'allow_attachments' => true, 'allow_replies' => true,
            'subscribed_by_default' => true, 'counts_for_completion' => false, 'status' => 'open'];
        $row = array_filter($v, fn ($x) => $x !== null) + ['company_id' => app(CompanyContext::class)->companyId, 'course_id' => $courseId, 'code' => sprintf('FORO-%02d', $n),
            'created_by' => ForumAccess::me(), 'updated_by' => ForumAccess::me()];
        $row = array_map(fn ($x) => is_bool($x) ? ($x ? 'true' : 'false') : $x, $row);

        return DB::selectOne('insert into course_forums ('.implode(', ', array_keys($row)).') values ('.implode(', ', array_fill(0, count($row), '?')).') returning id', array_values($row))->id;
    }

    /** Por qué no se puede escribir ahora en el foro (null = se puede). $thread = null para abrir un tema. */
    public static function closedReason(object $f, ?object $thread = null): ?string
    {
        $at = fn (string $d) => Carbon::parse($d)->timezone('America/Lima')->format('d/m/Y H:i');

        return match (true) {
            $f->status === 'archived' || $f->course_status === 'archived' => 'El foro está archivado: se lee, pero ya no recibe mensajes.',
            $f->status === 'closed' => 'El foro está cerrado: se lee, pero ya no recibe mensajes.',
            $f->status === 'draft' => 'El foro está en borrador: ábrelo para que reciba mensajes.',
            $f->opens_at && strtotime($f->opens_at) > time() => 'El foro abre el '.$at($f->opens_at).'.',
            $f->closes_at && strtotime($f->closes_at) <= time() => 'El foro cerró el '.$at($f->closes_at).'.',
            ! $thread && $f->who_can_post === 'trainers_only' && ! $f->staff => 'En este foro solo abre temas el capacitador.',
            $thread && ! $f->allow_replies => 'Este foro no admite respuestas.',
            $thread && ($thread->status === 'closed' || $thread->is_locked) => 'El tema está cerrado: se lee, pero ya no admite respuestas.',
            $thread && $thread->moderation_status !== 'published' => 'El tema aún no está publicado.',
            default => null,
        };
    }

    /** Abre un tema con su primer mensaje. @return array{0: string, 1: string} tema y mensaje */
    public static function openThread(object $f, string $title, string $body, ?string $fileId): array
    {
        self::assertOpen($f, null);

        return DB::transaction(function () use ($f, $title, $body, $fileId) {
            DB::selectOne('select id from course_forums where id = ? for update', [$f->id]);   // numeración sin huecos ni repetidos
            $n = (int) DB::selectOne('select coalesce(max(thread_number), 0) + 1 as n from forum_threads where forum_id = ?', [$f->id])->n;
            $tid = DB::selectOne('insert into forum_threads (company_id, forum_id, thread_number, title, author_user_id, author_enrollment_id, moderation_status, created_by, updated_by)
                                  values (?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
                [$f->company_id, $f->id, $n, $title, ForumAccess::me(), $f->enrollment?->id, self::birthStatus($f), ForumAccess::me(), ForumAccess::me()])->id;

            return [$tid, self::insertPost($f, $tid, null, $body, $fileId)];
        });
    }

    public static function reply(object $f, object $t, string $body, ?string $parent, ?string $fileId): string
    {
        self::assertOpen($f, $t);
        if ($parent !== null && ! DB::selectOne("select 1 as ok from forum_posts where id = ? and thread_id = ? and deleted_at is null and moderation_status = 'published'", [$parent, $t->id])) {
            throw self::invalid('parent_post_id', 'El mensaje al que respondes ya no está en este tema.');
        }

        return DB::transaction(fn () => self::insertPost($f, $t->id, $parent, $body, $fileId));
    }

    private static function assertOpen(object $f, ?object $t): void
    {
        if ($why = self::closedReason($f, $t)) {
            throw new ApiProblem(409, 'conflict', 'No se puede publicar', $why);
        }
    }

    /** RN-AUL-55: con moderación previa el mensaje del participante espera aprobación; el del personal se publica. */
    private static function birthStatus(object $f): string
    {
        return $f->moderation === 'before' && ! $f->staff ? 'pending' : 'published';
    }

    private static function insertPost(object $f, string $threadId, ?string $parent, string $body, ?string $fileId): string
    {
        $kind = match (true) {
            $f->staff => app(CompanyContext::class)->roleCode === 'trainer' ? 'trainer' : (app(CompanyContext::class)->roleCode === 'sst_manager' ? 'sst_manager' : 'other'),
            (bool) $f->enrollment->external_learner_id => 'external_learner',
            (bool) $f->enrollment->contractor_worker_id => 'contractor_worker',
            (bool) $f->enrollment->worker_id => 'worker',
            default => 'other',
        };
        if ($fileId !== null) {
            self::assertAttachment($f, $fileId);
        }
        $status = self::birthStatus($f);
        $id = DB::selectOne('insert into forum_posts (company_id, thread_id, forum_id, parent_post_id, author_user_id, author_kind, body, attachment_file_id, is_trainer_answer, moderation_status, created_by, updated_by)
                             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
            [$f->company_id, $threadId, $f->id, $parent, ForumAccess::me(), $kind, $body, $fileId, $f->staff ? 'true' : 'false', $status, ForumAccess::me(), ForumAccess::me()])->id;
        if ($fileId !== null) {
            DB::update("update files set module_code = 'AUL', entity_type = 'forum_posts', entity_id = ?, updated_by = ? where id = ?", [$id, ForumAccess::me(), $fileId]);
        }
        // Primera respuesta del personal a la consulta de otra persona: cumple el plazo de respuesta.
        if ($f->staff) {
            DB::update('update forum_threads set first_answer_at = coalesce(first_answer_at, now()) where id = ? and author_user_id <> ?', [$threadId, ForumAccess::me()]);
        }
        self::recount($threadId);
        self::syncLesson($f->id, ForumAccess::me());

        return $id;
    }

    private static function assertAttachment(object $f, string $fileId): void
    {
        $file = DB::selectOne("select id, size_bytes, is_medical, entity_id from files where id = ? and uploaded_by = ? and status = 'available' and deleted_at is null", [$fileId, ForumAccess::me()]);
        if (! $f->allow_attachments) {
            throw self::invalid('attachment_file_id', 'Este foro no admite adjuntos.');
        }
        if (! $file || $file->is_medical || $file->entity_id) {
            throw self::invalid('attachment_file_id', 'Vuelve a adjuntar el archivo.');
        }
        if ((int) $file->size_bytes > ($max = self::attachmentMaxMb()) * 1024 * 1024) {
            throw self::invalid('attachment_file_id', "El adjunto pesa más de {$max} MB.");
        }
    }

    /** RN-AUL-56: el autor corrige su mensaje dentro de la ventana; se guarda el texto original. */
    public static function edit(object $f, object $t, object $p, string $body): void
    {
        $minutes = self::editMinutes();
        if ($p->author_user_id !== ForumAccess::me()) {
            throw ApiProblem::forbidden('Solo su autor edita el mensaje.');
        }
        if (! in_array($p->moderation_status, ['published', 'pending'], true) || (int) $p->reports_count > 0) {
            throw new ApiProblem(409, 'conflict', 'En moderación', 'El mensaje está en revisión o ya fue moderado: no se edita.');
        }
        if (strtotime($p->created_at) + $minutes * 60 < time()) {
            throw new ApiProblem(409, 'conflict', 'Pasó el tiempo para editar', "Un mensaje se edita en los primeros {$minutes} minutos. Escribe otro con la corrección.");
        }
        if ($why = self::closedReason($f, self::isFirst($p) ? null : $t)) {
            throw new ApiProblem(409, 'conflict', 'No se puede editar', $why);
        }
        DB::transaction(function () use ($f, $p, $body) {
            DB::update('update forum_posts set original_body = coalesce(original_body, body), body = ?, edited_at = now(), edit_count = edit_count + 1, updated_by = ? where id = ?', [$body, ForumAccess::me(), $p->id]);
            if (self::birthStatus($f) === 'pending' && $p->moderation_status === 'published') {
                self::setStatus($p, 'pending');   // con moderación previa, lo corregido también se aprueba
            }
        });
    }

    /** RN-AUL-58: un reporte por persona y mensaje; al llegar al límite se oculta hasta que un moderador decida. @return bool si se ocultó */
    public static function report(object $p, string $reason, ?string $detail): bool
    {
        if ($p->author_user_id === ForumAccess::me()) {
            throw new ApiProblem(409, 'conflict', 'Es tu mensaje', 'No puedes reportar tu propio mensaje.');
        }

        return DB::transaction(function () use ($p, $reason, $detail) {
            $p = DB::selectOne('select * from forum_posts where id = ? for update', [$p->id]);
            if (DB::selectOne('select 1 as ok from forum_reports where post_id = ? and reported_by = ?', [$p->id, ForumAccess::me()])) {
                throw new ApiProblem(409, 'conflict', 'Ya lo reportaste', 'Ya reportaste este mensaje: el moderador lo va a revisar.');
            }
            DB::insert('insert into forum_reports (company_id, post_id, thread_id, reported_by, reason, detail, created_by) values (?, ?, ?, ?, ?, ?, ?)',
                [$p->company_id, $p->id, $p->thread_id, ForumAccess::me(), $reason, $detail, ForumAccess::me()]);
            DB::update('update forum_posts set reports_count = reports_count + 1 where id = ?', [$p->id]);
            // Lo que el moderador ya revisó y dejó publicado vuelve a contar desde su decisión.
            $since = (int) DB::selectOne('select count(*) as n from forum_reports where post_id = ? and (?::timestamptz is null or reported_at > ?::timestamptz)', [$p->id, $p->moderated_at, $p->moderated_at])->n;
            if ($p->moderation_status !== 'published' || $since < max(1, (int) LegalParams::number('aul.forum_reports_to_hide', 3))) {
                return false;
            }
            self::setStatus($p, 'pending');

            return true;
        });
    }

    /** Decisión del moderador: approve (pendiente → publicado), reject (pendiente → rechazado), hide (publicado o reportado → oculto). */
    public static function moderate(object $f, object $p, string $decision, ?string $reason): void
    {
        $to = ['approve' => 'published', 'reject' => 'rejected', 'hide' => 'hidden'][$decision];
        $reported = (int) $p->reports_count > 0;
        $ok = match ($decision) {
            'approve' => $p->moderation_status === 'pending' || ($p->moderation_status === 'published' && $reported),
            'reject' => $p->moderation_status === 'pending',
            default => $p->moderation_status === 'published' || ($p->moderation_status === 'pending' && $reported),
        };
        if (! $ok) {
            throw new ApiProblem(409, 'conflict', 'Ya está decidido', 'Este mensaje ya fue moderado.');
        }
        if ($decision === 'hide' && $f->moderation === 'none' && ! $reported) {
            throw new ApiProblem(409, 'conflict', 'Foro sin moderación', 'En un foro sin moderación solo se oculta un mensaje que alguien reportó.');
        }
        DB::transaction(function () use ($p, $to, $reason) {
            DB::update('update forum_posts set moderated_by = ?, moderated_at = now(), moderation_reason = ? where id = ?', [ForumAccess::me(), $reason, $p->id]);
            self::setStatus($p, $to);
            self::audit('aul.forum_post_moderated', 'forum_posts', $p->id, ['from' => $p->moderation_status, 'to' => $to, 'reason' => $reason, 'reports' => (int) $p->reports_count]);
        });
    }

    /** Cambia el estado del mensaje; el primer mensaje arrastra a su tema. Recalcula contadores y la lección del autor. */
    private static function setStatus(object $p, string $status): void
    {
        DB::update('update forum_posts set moderation_status = ?, updated_by = ? where id = ?', [$status, ForumAccess::me(), $p->id]);
        $authors = [$p->author_user_id];
        if (self::isFirst($p)) {
            DB::update('update forum_threads set moderation_status = ?, updated_by = ? where id = ?', [$status, ForumAccess::me(), $p->thread_id]);
            $authors = array_column(DB::select('select distinct author_user_id as id from forum_posts where thread_id = ? and deleted_at is null', [$p->thread_id]), 'id');
        }
        self::recount($p->thread_id);
        foreach ($authors as $author) {
            self::syncLesson($p->forum_id, $author);
        }
    }

    public static function isFirst(object $p): bool
    {
        return DB::selectOne('select id from forum_posts where thread_id = ? and deleted_at is null order by created_at, id limit 1', [$p->thread_id])?->id === $p->id;
    }

    /** RN-AUL-57: retira el dato personal de un tercero del texto, del original y del título; el dato no queda en la bitácora. */
    public static function redact(object $p, object $t, ?string $fragment, bool $attachment, string $reason): void
    {
        $mark = '[dato personal retirado]';
        $found = $fragment !== null && (str_contains($p->body, $fragment) || str_contains((string) $p->original_body, $fragment) || str_contains($t->title, $fragment));
        if ($fragment !== null && ! $found) {
            throw self::invalid('fragment', 'Ese texto no está en el mensaje: cópialo tal como aparece.');
        }
        if ($attachment && ! $p->attachment_file_id) {
            throw self::invalid('remove_attachment', 'El mensaje no tiene adjunto.');
        }
        if ($fragment === null && ! $attachment) {
            throw self::invalid('fragment', 'Copia el dato que se retira o marca el adjunto.');
        }
        DB::transaction(function () use ($p, $t, $fragment, $attachment, $reason, $mark) {
            if ($fragment !== null) {
                DB::update('update forum_posts set body = replace(body, ?, ?), original_body = replace(original_body, ?, ?), updated_by = ? where id = ?', [$fragment, $mark, $fragment, $mark, ForumAccess::me(), $p->id]);
                DB::update('update forum_threads set title = replace(title, ?, ?), updated_by = ? where id = ?', [$fragment, $mark, ForumAccess::me(), $t->id]);
                DB::update("update notifications set body = replace(body, ?, ?) where subject_id = ? and event_code like 'aul.forum%'", [$fragment, $mark, $t->id]);
            }
            if ($attachment) {
                DB::update('update forum_posts set attachment_file_id = null, updated_by = ? where id = ?', [ForumAccess::me(), $p->id]);
                DB::update("update files set status = 'deleted', deleted_at = now(), updated_by = ? where id = ?", [ForumAccess::me(), $p->attachment_file_id]);
            }
            self::audit('aul.forum_personal_data_removed', 'forum_posts', $p->id, ['reason' => $reason, 'text' => $fragment !== null, 'attachment' => $attachment]);
        });
    }

    /** Marca la respuesta del capacitador a la consulta (una por tema); vuelve a llamarla para quitar la marca. */
    public static function markAnswer(object $p, object $t): bool
    {
        if ($p->moderation_status !== 'published' || self::isFirst($p)) {
            throw new ApiProblem(409, 'conflict', 'No es una respuesta', 'Marca como respuesta un mensaje publicado que conteste la consulta.');
        }
        $on = $p->marked_as_answer_at === null;
        DB::transaction(function () use ($p, $t, $on) {
            DB::update('update forum_posts set marked_as_answer_at = null, marked_as_answer_by = null where thread_id = ? and marked_as_answer_at is not null', [$t->id]);
            if ($on) {
                DB::update('update forum_posts set marked_as_answer_at = now(), marked_as_answer_by = ? where id = ?', [ForumAccess::me(), $p->id]);
                DB::update('update forum_threads set first_answer_at = coalesce(first_answer_at, now()) where id = ?', [$t->id]);
            }
        });

        return $on;
    }

    /** Mueve el tema a otro foro del mismo curso, con sus mensajes. */
    public static function move(object $t, object $from, string $forumId): void
    {
        $to = DB::selectOne("select id from course_forums where id = ? and course_id = ? and id <> ? and status in ('open', 'closed') and deleted_at is null", [$forumId, $from->course_id, $from->id]);
        if (! $to) {
            throw self::invalid('forum_id', 'Elige otro foro del mismo curso.');
        }
        DB::transaction(function () use ($t, $from, $to) {
            DB::selectOne('select id from course_forums where id = ? for update', [$to->id]);
            $n = (int) DB::selectOne('select coalesce(max(thread_number), 0) + 1 as n from forum_threads where forum_id = ?', [$to->id])->n;
            DB::update('update forum_threads set forum_id = ?, thread_number = ?, updated_by = ? where id = ?', [$to->id, $n, ForumAccess::me(), $t->id]);
            DB::update('update forum_posts set forum_id = ? where thread_id = ?', [$to->id, $t->id]);
            // La suscripción al tema lo acompaña.
            DB::update('update forum_subscriptions set forum_id = ? where thread_id = ? and deleted_at is null', [$to->id, $t->id]);
            self::recount($t->id);
            self::recountForum($from->id);
        });
    }

    /** Contadores: solo cuentan los mensajes publicados. */
    public static function recount(string $threadId): void
    {
        $t = DB::selectOne("update forum_threads t set posts_count = x.n, last_post_at = x.at, last_post_user_id = x.who
              from (select count(*) as n, max(p.created_at) as at, (array_agg(p.author_user_id order by p.created_at desc))[1] as who
                      from forum_posts p where p.thread_id = ? and p.deleted_at is null and p.moderation_status = 'published') x
             where t.id = ? returning t.forum_id", [$threadId, $threadId]);
        self::recountForum($t->forum_id);
    }

    private static function recountForum(string $forumId): void
    {
        DB::update("update course_forums f set threads_count = x.n, posts_count = x.posts, last_post_at = x.at
              from (select count(*) as n, coalesce(sum(posts_count), 0) as posts, max(last_post_at) as at from forum_threads where forum_id = ? and deleted_at is null and moderation_status = 'published') x
             where f.id = ?", [$forumId, $forumId]);
    }

    /**
     * RN-AUL-59: participación publicada del usuario en el foro y lo que le falta. min_posts cuenta todos sus mensajes; min_replies,
     * los que responden en un tema ya abierto.
     *
     * @return array{posts: int, replies: int, missing_posts: int, missing_replies: int, complete: bool}
     */
    public static function participation(object $f, string $user, ?ConnectionInterface $db = null): array
    {
        $r = ($db ?? DB::connection())->selectOne("select count(*) as posts, count(*) filter (where p.id <> (select x.id from forum_posts x where x.thread_id = p.thread_id order by x.created_at, x.id limit 1)) as replies
                              from forum_posts p join forum_threads t on t.id = p.thread_id and t.deleted_at is null and t.moderation_status = 'published'
                             where p.forum_id = ? and p.author_user_id = ? and p.deleted_at is null and p.moderation_status = 'published'", [$f->id, $user]);
        $mp = max(0, (int) $f->min_posts_for_completion - (int) $r->posts);
        $mr = max(0, (int) $f->min_replies_for_completion - (int) $r->replies);

        return ['posts' => (int) $r->posts, 'replies' => (int) $r->replies, 'missing_posts' => $mp, 'missing_replies' => $mr, 'complete' => ! $f->counts_for_completion || ($mp === 0 && $mr === 0)];
    }

    /** «Te faltan 2 mensajes, uno de ellos una respuesta» */
    public static function missingText(array $p): string
    {
        $parts = array_filter([
            $p['missing_posts'] ? $p['missing_posts'].($p['missing_posts'] === 1 ? ' mensaje' : ' mensajes') : null,
            $p['missing_replies'] ? $p['missing_replies'].($p['missing_replies'] === 1 ? ' respuesta a otro tema' : ' respuestas a otros temas') : null,
        ]);

        return $parts ? 'Te falta publicar '.implode(' y ', $parts).' en el foro.' : 'Ya cumpliste la participación del foro.';
    }

    /** Da por hecha la lección del foro al cumplir la participación, o la reabre si un mensaje se ocultó antes de terminar el curso. */
    public static function syncLesson(string $forumId, string $user): void
    {
        $f = DB::selectOne('select f.* from course_forums f join course_lessons l on l.id = f.lesson_id and l.deleted_at is null where f.id = ? and f.counts_for_completion', [$forumId]);
        $e = $f ? ForumAccess::enrollment($f->course_id, $user) : null;
        if (! $e || ! in_array($e->status, ['enrolled', 'in_progress'], true)) {
            return;
        }
        $done = ! empty((json_decode($e->lesson_progress ?? '{}', true) ?: [])[$f->lesson_id]['done']);
        $complete = self::participation($f, $user)['complete'];
        // La lección bloqueada por el recorrido se completa después, cuando se abra (AulController::done vuelve a comprobarlo).
        if ($complete !== $done && (! $complete || AulController::lockedReason($e, $f->lesson_id) === null)) {
            Progress::mark($e, $f->lesson_id, ['done' => $complete, 'at' => now()->toIso8601String()]);
        }
    }

    public static function audit(string $action, string $table, ?string $id, array $changes): void
    {
        $ctx = app(CompanyContext::class);
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', ?, 'AUL', ?, ?, ?::jsonb)",
            [$ctx->companyId, ForumAccess::me(), $ctx->roleCode, $action, $table, $id, json_encode($changes, JSON_UNESCAPED_UNICODE)]);
    }

    public static function invalid(string $field, string $msg): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
