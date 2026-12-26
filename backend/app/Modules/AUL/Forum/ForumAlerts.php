<?php

namespace App\Modules\AUL\Forum;

use App\Core\Support\LegalParams;
use App\Modules\AUL\AulAlerts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Avisos §10 de los foros (M-AUL). Ningún aviso lleva el texto del mensaje: solo el curso, el foro y el tema.
 *  aul.forum_reply           tema o respuesta nueva → suscriptores del foro o del tema con aviso inmediato (app y correo)
 *  aul.forum_digest          lo mismo en un resumen diario, desde aul.forum_daily_digest_hour (app y correo)
 *  aul.forum_unanswered      consulta sin responder al vencer su plazo → capacitador y Jefe SST (app y correo)
 *  aul.forum_pending         mensajes por moderar → capacitador y Jefe SST: al quedar pendientes y resumen diario (app)
 *  aul.forum_reported        mensaje que llegó al límite de reportes → capacitador y Jefe SST (app y correo)
 *  aul.forum_moderated       mensaje aprobado, rechazado u oculto → su autor (app)
 *  aul.forum_participation   falta participación y el curso está por vencer → participante (app)
 * El foro suscribe a los matriculados y al capacitador cuando «subscribed_by_default» está activo; cada persona lo cambia o lo silencia.
 */
final class ForumAlerts
{
    /** Personas del curso con su suscripción efectiva: la del tema, si no la del foro y, si no, la del foro por defecto. */
    private const AUDIENCE = "with people as (
            select w.user_id, e.worker_id, '/mi/foros/' as base from course_enrollments e join workers w on w.id = e.worker_id
             where e.course_id = :course and e.deleted_at is null and e.status <> 'cancelled' and (e.access_until is null or e.access_until > now()) and w.user_id is not null
            union select coalesce(x.user_id, e.user_id), null, '/aula/foros/' from course_enrollments e left join external_learners x on x.id = e.external_learner_id and x.deleted_at is null
             where e.course_id = :course and e.worker_id is null and e.deleted_at is null and e.status <> 'cancelled' and (e.access_until is null or e.access_until > now())
            union select tp.trainer_user_id, null, '/m/aul/foros/' from trainer_permissions tp where tp.course_id = :course and tp.deleted_at is null and tp.trainer_user_id is not null
               and (tp.valid_from is null or tp.valid_from <= current_date) and (tp.valid_until is null or tp.valid_until >= current_date)
            union select s.user_id, null, '/m/aul/foros/' from forum_subscriptions s join memberships m on m.user_id = s.user_id and m.status = 'active' and m.deleted_at is null
               join roles r on r.id = m.role_id and coalesce(r.base_role_code, r.code) not in ('worker', 'external_learner', 'contractor_admin', 'trainer')
             where s.forum_id = :forum and s.deleted_at is null),
        audience as (
            select distinct on (p.user_id) p.user_id, p.worker_id, p.base,
                   case when coalesce(st.muted, sf.muted, false) then 'none' else coalesce(st.frequency, sf.frequency, case when f.subscribed_by_default then 'instant' else 'none' end) end as frequency,
                   coalesce(sf.last_notified_at, now() - interval '1 day') as since
              from people p join course_forums f on f.id = :forum
              left join forum_subscriptions sf on sf.forum_id = f.id and sf.user_id = p.user_id and sf.thread_id is null and sf.deleted_at is null
              left join forum_subscriptions st on st.forum_id = f.id and st.user_id = p.user_id and st.thread_id = :thread and st.deleted_at is null
             where p.user_id is not null order by p.user_id, p.worker_id nulls last)";

    /** Mensaje recién publicado (o aprobado): avisa a los suscriptores con aviso inmediato, menos a su autor. */
    public static function published(string $postId): void
    {
        self::quietly(function () use ($postId) {
            $p = self::post($postId);
            $new = Forums::isFirst($p);
            DB::insert(self::AUDIENCE." insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                select cast(:company as uuid), 'aul.forum_reply', 'AUL', cast(:subject as uuid), a.user_id, a.worker_id, :title, :body, a.base || :link, 'normal', 'aul.forum_reply:' || :post || ':' || coalesce(a.worker_id, a.user_id)
                  from audience a where a.frequency = 'instant' and a.user_id <> :author on conflict do nothing",
                ['course' => $p->course_id, 'forum' => $p->forum_id, 'thread' => $p->thread_id, 'company' => $p->company_id, 'subject' => $p->thread_id,
                    'title' => $new ? 'Nuevo tema en el foro del curso' : 'Nueva respuesta en el foro del curso',
                    'body' => mb_substr("Curso «{$p->course_title}», foro «{$p->forum_title}»: ".($new ? 'se abrió el tema' : 'hay una respuesta en el tema')." «{$p->thread_title}».", 0, 500),
                    'link' => "{$p->forum_id}?tema={$p->thread_id}", 'post' => $postId, 'author' => $p->author_user_id]);
        });
    }

    /** Mensaje que espera aprobación. */
    public static function pending(string $postId): void
    {
        self::toStaff($postId, 'aul.forum_pending', 'Mensaje del foro por moderar', 'espera tu aprobación', 'normal');
    }

    /** Mensaje que llegó al límite de reportes y se ocultó. */
    public static function reported(string $postId): void
    {
        self::toStaff($postId, 'aul.forum_reported', 'Mensaje del foro reportado', 'se ocultó por los reportes y espera tu decisión', 'high');
    }

    private static function toStaff(string $postId, string $event, string $title, string $what, string $priority): void
    {
        self::quietly(function () use ($postId, $event, $title, $what, $priority) {
            $p = self::post($postId);
            foreach (self::staff(DB::connection(), $p->course_id) as $u) {
                AulAlerts::note(DB::connection(), $p->company_id, $event, $p->thread_id, $u, null, $title, "Un mensaje del foro «{$p->forum_title}» (curso «{$p->course_title}») {$what}.",
                    '/m/aul/foros?ver=moderacion', $priority, "{$event}:{$postId}:".now()->format('YmdHi'));
            }
        });
    }

    /** Decisión del moderador → autor del mensaje. */
    public static function moderated(string $postId): void
    {
        self::quietly(function () use ($postId) {
            $p = self::post($postId);
            $what = ['published' => 'fue aprobado y ya se ve en el foro', 'rejected' => 'no se publicó', 'hidden' => 'fue ocultado'][$p->moderation_status] ?? null;
            $e = ForumAccess::enrollment($p->course_id, $p->author_user_id);
            if ($what) {
                AulAlerts::note(DB::connection(), $p->company_id, 'aul.forum_moderated', $p->thread_id, $p->author_user_id, $e?->worker_id, 'Tu mensaje del foro',
                    "Tu mensaje en el tema «{$p->thread_title}» {$what}.".($p->moderation_reason ? " Motivo: {$p->moderation_reason}" : ''),
                    ($e?->worker_id ? '/mi/foros/' : ($e ? '/aula/foros/' : '/m/aul/foros/'))."{$p->forum_id}?tema={$p->thread_id}", 'normal', "aul.forum_moderated:{$postId}:".now()->format('YmdHis'));
            }
        });
    }

    // ------------------------------------------------------------------ Cada hora (AulAlerts)

    /** @param ?bool $digest null = los resúmenes solo desde aul.forum_daily_digest_hour; true/false para forzarlo. */
    public static function forCompany(ConnectionInterface $db, string $company, ?bool $digest = null): int
    {
        $n = self::unanswered($db, $company) + self::missing($db, $company);
        if ($digest ?? ((int) now('America/Lima')->format('G') >= (int) LegalParams::number('aul.forum_daily_digest_hour', 8))) {
            $n += self::digest($db, $company) + self::pendingSummary($db, $company);
        }

        return $n;
    }

    /** Consultas de participantes sin respuesta del personal. :sla = horas generales cuando el foro no fija las suyas. */
    public const UNANSWERED = "from forum_threads t join course_forums f on f.id = t.forum_id and f.deleted_at is null and f.status in ('open', 'closed') and f.forum_type = 'questions'
          join courses c on c.id = f.course_id and c.deleted_at is null
         where t.deleted_at is null and t.moderation_status = 'published' and t.status = 'open' and t.first_answer_at is null and t.author_enrollment_id is not null";

    private static function unanswered(ConnectionInterface $db, string $company): int
    {
        $sla = max(1, (int) LegalParams::number('aul.forum_answer_sla_hours', 48));
        $n = 0;
        foreach ($db->select('select t.id, t.title, f.id as forum_id, f.title as forum, f.course_id, c.title as course, coalesce(f.answer_sla_hours, ?) as sla '.self::UNANSWERED.'
                              and t.created_at + make_interval(hours => coalesce(f.answer_sla_hours, ?)) <= now()', [$sla, $sla]) as $t) {
            foreach (self::staff($db, $t->course_id) as $u) {
                $n += AulAlerts::note($db, $company, 'aul.forum_unanswered', $t->id, $u, null, 'Consulta del foro sin responder',
                    "La consulta «{$t->title}» del curso «{$t->course}» pasó su plazo de {$t->sla} horas sin respuesta del capacitador.", "/m/aul/foros/{$t->forum_id}?tema={$t->id}", 'high', "aul.forum_unanswered:{$t->id}");
            }
        }

        return $n;
    }

    private static function pendingSummary(ConnectionInterface $db, string $company): int
    {
        $n = 0;
        $by = [];
        foreach ($db->select("select f.course_id, count(*) as n from forum_posts p join course_forums f on f.id = p.forum_id and f.deleted_at is null
                               where p.deleted_at is null and p.moderation_status = 'pending' group by f.course_id") as $r) {
            foreach (self::staff($db, $r->course_id) as $u) {
                $by[$u] = ($by[$u] ?? 0) + (int) $r->n;
            }
        }
        foreach ($by as $u => $count) {
            $n += AulAlerts::note($db, $company, 'aul.forum_pending', $company, $u, null, 'Mensajes del foro por moderar',
                $count === 1 ? 'Hay 1 mensaje del foro esperando tu decisión.' : "Hay {$count} mensajes de los foros esperando tu decisión.", '/m/aul/foros?ver=moderacion', 'normal',
                'aul.forum_pending:resumen:'.now('America/Lima')->format('Y-m-d'));
        }

        return $n;
    }

    /** Resumen diario de cada foro para quien lo eligió así. */
    private static function digest(ConnectionInterface $db, string $company): int
    {
        $n = 0;
        $today = now('America/Lima')->format('Y-m-d');
        foreach ($db->select("select distinct f.id, f.title, f.course_id, c.title as course from forum_subscriptions s join course_forums f on f.id = s.forum_id and f.deleted_at is null
                                join courses c on c.id = f.course_id where s.deleted_at is null and s.frequency = 'daily' and not s.muted and s.thread_id is null") as $f) {
            $rows = $db->select(self::AUDIENCE." select a.*, (select count(*) from forum_posts p join forum_threads t on t.id = p.thread_id and t.moderation_status = 'published' and t.deleted_at is null
                                    where p.forum_id = :forum and p.deleted_at is null and p.moderation_status = 'published' and p.author_user_id <> a.user_id and coalesce(p.moderated_at, p.created_at) > a.since) as news
                                  from audience a where a.frequency = 'daily'", ['course' => $f->course_id, 'forum' => $f->id, 'thread' => null]);
            foreach ($rows as $r) {
                if ((int) $r->news === 0) {
                    continue;
                }
                $sent = AulAlerts::note($db, $company, 'aul.forum_digest', $f->id, $r->user_id, $r->worker_id, 'Resumen del foro del curso',
                    "El foro «{$f->title}» del curso «{$f->course}» tiene ".($r->news == 1 ? '1 mensaje nuevo.' : "{$r->news} mensajes nuevos."), $r->base.$f->id, 'normal', "aul.forum_digest:{$f->id}:{$today}");
                if ($sent) {
                    $db->update('update forum_subscriptions set last_notified_at = now() where forum_id = ? and user_id = ? and thread_id is null and deleted_at is null', [$f->id, $r->user_id]);
                }
                $n += $sent;
            }
        }

        return $n;
    }

    /** Falta participación en un foro que cuenta para completar y el curso está por vencer (course_due_notice_days). */
    private static function missing(ConnectionInterface $db, string $company): int
    {
        $days = max(0, (int) LegalParams::number('course_due_notice_days', 7));
        $due = "least(e.due_on, (e.access_until at time zone 'America/Lima')::date)";
        $n = 0;
        foreach ($db->select(
            "select e.id, e.worker_id, coalesce(w.user_id, x.user_id, e.user_id) as user_id, {$due} as due, f.id as forum_id, f.min_posts_for_completion, f.min_replies_for_completion, f.counts_for_completion, c.title
               from course_enrollments e join course_forums f on f.course_id = e.course_id and f.deleted_at is null and f.counts_for_completion and f.status = 'open'
               join course_lessons l on l.id = f.lesson_id and l.deleted_at is null and l.is_required join courses c on c.id = e.course_id
               left join workers w on w.id = e.worker_id left join external_learners x on x.id = e.external_learner_id and x.deleted_at is null
              where e.deleted_at is null and e.status in ('enrolled', 'in_progress') and not coalesce((e.lesson_progress -> l.id::text ->> 'done')::boolean, false)
                and {$due} between (now() at time zone 'America/Lima')::date and (now() at time zone 'America/Lima')::date + ?::int", [$days]) as $r) {
            $f = (object) ['id' => $r->forum_id, 'min_posts_for_completion' => $r->min_posts_for_completion, 'min_replies_for_completion' => $r->min_replies_for_completion, 'counts_for_completion' => true];
            $part = $r->user_id ? Forums::participation($f, $r->user_id, $db) : null;
            if ($part && ! $part['complete']) {
                $n += AulAlerts::note($db, $company, 'aul.forum_participation', $r->forum_id, $r->user_id, $r->worker_id, 'Te falta participar en el foro',
                    Forums::missingText($part)." El curso «{$r->title}» vence el ".implode('/', array_reverse(explode('-', substr((string) $r->due, 0, 10)))).'.',
                    ($r->worker_id ? '/mi/foros/' : '/aula/foros/').$r->forum_id, 'normal', "aul.forum_participation:{$r->id}:{$r->forum_id}:{$r->due}");
            }
        }

        return $n;
    }

    /** Capacitadores del curso y Jefe SST. @return list<string> */
    private static function staff(ConnectionInterface $db, string $courseId): array
    {
        return array_values(array_unique([...AulAlerts::trainers($db, $courseId), ...AulAlerts::roleUsers($db, ['sst_manager'])]));
    }

    private static function post(string $id): object
    {
        return DB::selectOne('select p.*, t.title as thread_title, f.title as forum_title, f.course_id, c.title as course_title from forum_posts p join forum_threads t on t.id = p.thread_id
                                join course_forums f on f.id = p.forum_id join courses c on c.id = f.course_id where p.id = ?', [$id]);
    }

    /** El aviso nunca interrumpe la acción: va en su punto de guardado. */
    private static function quietly(callable $fn): void
    {
        try {
            DB::transaction(fn () => $fn());
        } catch (Throwable $e) {
            report($e);
        }
    }
}
