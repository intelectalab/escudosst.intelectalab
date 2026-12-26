<?php

namespace App\Modules\NOT;

use App\Core\Contracts\MailChannel;
use App\Core\Contracts\MessagingChannel;
use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Modules\ACT\ReportPointController;
use App\Modules\Consultora\MailBrand;
use App\Modules\REC\RecordsService;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\USR\AccountNoticeMail;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Entrega por correo y WhatsApp de los avisos que ya están en la campana (M-NOT, docs/09 §2 y §3). Corre cada minuto
 * (escudo:alerts-deliver) sobre los avisos recientes y deja cada intento en notification_deliveries (inalterable):
 *
 *  Correo inmediato (Laravel Mail, como el resumen diario): avisos críticos de cualquier módulo, accidente incapacitante
 *    (M-ACC §10), convocatoria a elecciones del comité (M-COM) y fallas de sincronización con Moodle (M-AUL). Respeta las
 *    preferencias de la persona (correo desactivado para todo o para ese módulo = «suppressed»), salvo en los avisos
 *    críticos (priority = 'critical'), que llegan igual. La regla de la empresa manda siempre: aviso o canal desactivado por
 *    la empresa = «suppressed» también para los críticos. Los avisos del resumen diario (SstAlerts) ya salen en ese correo
 *    y no se repiten.
 *  WhatsApp (API Cloud de Meta, solo si está «en vivo»): avisos críticos (accidente mortal o incidente peligroso, plazo de
 *    notificación obligatoria), convocatoria y apertura de la votación, enlace personal para votar y respuesta al reportante
 *    de un acto o condición; el resto del resumen diario SST va en un solo mensaje por persona y día. Solo a quien aceptó
 *    WhatsApp (workers.whatsapp_opt_in, con celular) y no lo desactivó en sus preferencias (RN-NOT-04); un aviso crítico llega
 *    aunque lo haya desactivado, pero nunca sin la aceptación de WhatsApp. Las variables
 *    no llevan datos médicos: el detalle se ve en la app con el enlace.
 * Sin WhatsApp en vivo no se intenta nada: los avisos quedan en la app (y en el correo) como siempre.
 */
final class AlertDelivery
{
    /** Ventana de avisos que se miran (los más viejos ya no se entregan por estos canales). */
    private const WINDOW = '16 hours';

    /** Avisos que siempre van por correo en el momento (además de los críticos). */
    private const EMAIL_EVENTS = ['com.election_called', 'aul.lms_sync_failed', 'aul.enrolled', 'aul.course_due', 'aul.commitment_reminder', 'aul.course_completed', 'vta.paid_without_enrollment',
        // M-AUL §10 «Compromiso de culminación pendiente» (app y correo) y M-VTA §10 «Cupos sin asignar por vencer» (correo).
        'aul.commitment_pending', 'vta.license_unassigned',
        'vta.document_rejected', 'vta.webhook_invalid_signature',
        // M-AUL §10, foros: respuesta nueva (inmediata o resumen diario), consulta sin responder y mensaje reportado.
        'aul.forum_reply', 'aul.forum_digest', 'aul.forum_unanswered', 'aul.forum_reported',
        // Canal «correo» de la tabla §10 de cada ficha (además de la campana).
        'acc.notification_overdue', 'acr.overdue', 'aui.upcoming', 'aui.external_due', 'cap.certificate_valid', 'cap.certificate_voided', 'cap.session_call', 'cap.expired_required',
        'cap.pending_validation', 'com.term_ending', 'com.meeting_upcoming', 'doc.review_pending', 'doc.review_due', 'dsh.kpi_red', 'emo.appointment', 'est.month_missing',
        'inv.team_assigned', 'ipc.submitted', 'ipc.review_required', 'ipc.review', 'mag.exceeds_limit', 'mag.upcoming', 'pas.activity_overdue', 'pla.submitted', 'pla.plan_missing',
        'pol.in_review', 'pol.review_due', 'pre.submitted', 'pse.new_version', 'ris.grace_exceeded', 'sct.policy_expiring', 'sim.upcoming', 'sun.share_link_pending', 'sun.very_serious_gap',
        'trb.import_finished', 'trb.doc_expiring', 'ten.committee_threshold', 'ten.site_closing', 'lba.review_requested', 'lba.reassessment_due', 'eqe.due', 'fir.signature_requested',
        'sus.plan_changed', 'aud.mass_export', 'aud.medical_denied', 'dsh.monthly_summary', 'con.weekly_due', 'pas.monthly_progress',
        // M-CTR §10 (documento por vencer, observado; acreditación aprobada o suspendida), M-CON §10 (vinculación revocada) y M-API §10 (webhook con fallos).
        'ctr.document_expiring', 'ctr.document_observed', 'ctr.accreditation_accredited', 'ctr.accreditation_suspended', 'con.link_revoked', 'api.delivery_abandoned',
        // M-EMO §10: recordatorio de la cita del examen (correo, además de la app y WhatsApp).
        'emo.appointment_reminder',
        // Canal «correo» de M-PCA §10 (tema sin capacitación), M-MRL §10 (norma nueva o modificada, al publicar), M-RVD §10 (revisión
        // pendiente, Jefe SST y gerencia) y M-EPP §10 (stock bajo el mínimo).
        'pca.topic_without_training', 'mrl.norm_changed', 'rvd.missing', 'rvd.due', 'epp.low_stock'];

    /** Avisos que van por WhatsApp uno a uno (además de los críticos). */
    private const WHATSAPP_EVENTS = ['com.election_called', 'com.election_voting_open', 'com.vote_link', 'act.report_closed', 'aul.enrolled',
        // Canal «WhatsApp» de la tabla §10 de cada ficha (solo a quien lo aceptó, RN-NOT-04).
        'acr.assigned', 'acr.due_soon', 'ptr.approval_pending', 'ptr.suspended', 'emo.appointment', 'cap.session_call', 'com.agreement_due', 'com.agreement_overdue',
        'com.vote_reminder', 'doc.ack_requested', 'doc.ack_reminder', 'ris.pending', 'ris.reminder', 'psi.survey_open', 'lba.gap_due', 'ins.upcoming', 'ins.critical',
        'ipc.control_overdue', 'pas.activity_upcoming', 'vmd.followup_reminder', 'fir.signature_requested', 'fir.signature_reminder',
        // M-EMO §10 (recordatorio de la cita) y M-FOT §10 (fotocheck que pasa a no habilitado: inmediato).
        'emo.appointment_reminder', 'fot.blocked',
        // M-ACT §10 (reporte nuevo en mi sede: app y WhatsApp, inmediato) y M-PSI §10 (recordatorio antes del cierre de la encuesta).
        'act.new_report', 'psi.closing_soon'];

    /** Avisos del resumen diario (SstAlerts): por WhatsApp en un solo mensaje por persona y día. */
    public const DIGEST_EVENTS = ['acr.overdue', 'acr.due_soon', 'acc.notification', 'ipc.review', 'ins.late', 'emo.expiring', 'epp.expiring', 'fot.expiring',
        'cap.expiring', 'fot.blocked', 'act.untriaged', 'vul.adjustment_expiring', 'vul.adjustment_expired', 'des.return_to_work', 'amb.manifest_missing'];

    private ?MessagingChannel $wa = null;

    /** @var array<string, ?object> reglas por evento (de la empresa o globales) */
    private array $rules = [];

    /**
     * ¿Se entrega ahora por ese canal? false = suprimido por la regla de la empresa; null = esperar (horas de silencio).
     * Sin regla configurada, vale el canal por defecto de la ficha.
     */
    private function allowed(ConnectionInterface $db, string $event, string $channel, string $priority): ?bool
    {
        if (! array_key_exists($event, $this->rules)) {
            // Regla de la empresa del contexto o, si no tiene, la global. El filtro explícito es defensa adicional a la RLS.
            $this->rules[$event] = $db->selectOne(
                "select is_active, channels, quiet_hours_start, quiet_hours_end from notification_rules
                  where event_code = ? and deleted_at is null and (company_id is null or company_id = nullif(current_setting('app.company_id', true), '')::uuid)
                  order by company_id nulls last limit 1", [$event]);
        }
        $r = $this->rules[$event];
        if (! $r) {
            return true;
        }
        if (! $r->is_active || ($r->channels && ! in_array($channel, str_getcsv(trim((string) $r->channels, '{}')), true))) {
            return false;
        }
        if ($priority !== 'critical' && $r->quiet_hours_start && $r->quiet_hours_end) {
            $now = now('America/Lima')->format('H:i:s');
            $in = $r->quiet_hours_start <= $r->quiet_hours_end
                ? ($now >= $r->quiet_hours_start && $now < $r->quiet_hours_end)
                : ($now >= $r->quiet_hours_start || $now < $r->quiet_hours_end);
            if ($in) {
                return null;
            }
        }

        return true;
    }

    public function __construct(private AccountsService $accounts) {}

    /** @return array{email: int, whatsapp: int} envíos hechos (sin contar los omitidos) */
    public function run(): array
    {
        $companies = DB::connection('platform')->select(
            "select c.id from companies c join subscriptions s on s.company_id = c.id
              where c.deleted_at is null and c.status = 'active' and s.deleted_at is null and s.status in ('trialing','active','past_due','grace')"
        );
        $total = ['email' => 0, 'whatsapp' => 0];
        foreach ($companies as $c) {
            try {
                $n = $this->accounts->withCompany($c->id, fn (ConnectionInterface $db) => $this->forCompany($db, $c->id));
                $total['email'] += $n['email'];
                $total['whatsapp'] += $n['whatsapp'];
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $total;
    }

    /** @return array{email: int, whatsapp: int} */
    public function forCompany(ConnectionInterface $db, string $company): array
    {
        // RN-NOT-03 (revisión de seguridad): las reglas se guardan por evento mientras dura UNA empresa; run() usa la misma
        // instancia para todas, así que al pasar a otra empresa se vacían (si no, la regla de la primera valdría para las demás).
        $this->rules = [];
        $this->wa = app(MessagingChannel::class);
        $this->reportFeedback($db, $company);
        $front = rtrim((string) config('escudo.frontend_url'), '/');
        $name = $db->selectOne('select coalesce(trade_name, legal_name) as n from companies where id = ?', [$company])?->n ?? 'tu empresa';

        return ['email' => $this->emails($db, $company, $name, $front), 'whatsapp' => $this->wa->ready() ? $this->whatsapp($db, $company, $front) : 0];
    }

    // ---------------------------------------------------------------- Correo

    private function emails(ConnectionInterface $db, string $company, string $companyName, string $front): int
    {
        $rows = $db->select(
            // M-NOT §7: un aviso con intentos fallidos se reintenta con espera creciente (2, 4, 8… minutos) hasta max_retries.
            "select n.id, n.event_code, n.subject_id, n.recipient_user_id, n.title, n.body, n.link, n.priority, u.full_name, u.email, u.email_invalid_at,
                    (select count(*) from notification_deliveries d where d.notification_id = n.id and d.channel = 'email' and d.status = 'failed') as failures,
                    (select max(d.attempted_at) from notification_deliveries d where d.notification_id = n.id and d.channel = 'email' and d.status = 'failed') as last_failed_at
               from notifications n join users u on u.id = n.recipient_user_id and u.deleted_at is null
              where n.company_id = ? and n.deleted_at is null and coalesce(n.scheduled_for, n.created_at) > now() - interval '".self::WINDOW."'
                and coalesce(n.scheduled_for, n.created_at) <= now()
                and (n.priority = 'critical' or n.event_code = any(?::text[]) or (n.event_code = 'acc.event_registered' and n.priority = 'high'))
                and not exists (select 1 from notification_deliveries d where d.notification_id = n.id and d.channel = 'email' and d.status <> 'failed')
                and (select count(*) from notification_deliveries d where d.notification_id = n.id and d.channel = 'email' and d.status = 'failed') <= ?
              order by n.created_at limit 200",
            [$company, '{'.implode(',', self::EMAIL_EVENTS).'}', (int) LegalParams::number('max_retries', 3)]
        );
        $sent = 0;
        foreach ($rows as $n) {
            if ((int) $n->failures > 0 && strtotime((string) $n->last_failed_at) + 60 * (2 ** (int) $n->failures) > time()) {
                continue;   // espera creciente entre reintentos
            }
            if ($this->resolved($db, $company, $n, 'email')) {
                continue;
            }
            $ok = $this->allowed($db, $n->event_code, 'email', $n->priority);
            if ($ok === null) {
                continue;
            }
            if ($ok === false) {
                $this->record($db, $company, $n->id, 'email', 'suppressed', null, 'rule_off', 'La empresa desactivó este canal para este aviso.');

                continue;
            }
            // Modo «resumen diario» (SCR-NOT-03): lo no crítico espera al resumen de la hora digest_hour.
            if ($n->priority !== 'critical' && $db->selectOne("select 1 as ok from user_notification_prefs where company_id = ? and user_id = ? and channel = 'email'
                                                                 and event_category = '*' and digest_mode = 'daily' and deleted_at is null", [$company, $n->recipient_user_id])) {
                continue;
            }
            // RN-NOT-07: correo marcado como inválido por rebotes: no se envía.
            if ($n->email_invalid_at) {
                $this->record($db, $company, $n->id, 'email', 'suppressed', null, 'email_invalid', 'El correo de la persona está marcado como inválido.');

                continue;
            }
            // RN-NOT-05 (decisión de seguridad, grupo B): un aviso crítico (priority = 'critical') pasa por encima de lo que la
            // PERSONA apagó en sus preferencias (correo de todo o de ese módulo), pero no de la regla de la EMPRESA: si la empresa
            // desactivó el aviso o el canal, allowed() ya lo dejó como «rule_off» arriba.
            if ($n->priority !== 'critical' && $this->optedOut($db, $company, $n->recipient_user_id, 'email', $n->event_code)) {
                $this->record($db, $company, $n->id, 'email', 'suppressed', null, 'preference_off', 'La persona desactivó estos avisos por correo.');

                continue;
            }
            try {
                MailBrand::use($company);
                app(MailChannel::class)->send($n->email, new AlertMail(explode(' ', (string) $n->full_name)[0], $companyName, $n->title, (string) $n->body,
                    $front.($n->link ?: '/inicio'), $n->priority));
                $this->record($db, $company, $n->id, 'email', 'sent', null, null, null, (int) $n->failures + 1);
                $sent++;
            } catch (Throwable $e) {
                $this->record($db, $company, $n->id, 'email', 'failed', null, 'send_error', mb_substr($e->getMessage(), 0, 300), (int) $n->failures + 1);
            }
        }

        return $sent;
    }

    /**
     * RN-NOT-07: rebote de un correo informado por el proveedor (una fila nueva «bounced», la tabla es inalterable). Al llegar a
     * max_bounces rebotes, el correo del usuario se marca como inválido y se avisa al administrador de la cuenta.
     */
    public static function bounced(string $email, ?string $providerMessageId = null, ?string $reason = null): int
    {
        $p = DB::connection('platform');
        $u = $p->selectOne('select id, full_name, email_invalid_at from users where lower(email) = lower(?) and deleted_at is null', [$email]);
        if (! $u) {
            return 0;
        }
        $n = 0;
        foreach ($p->select('select id from companies where deleted_at is null') as $c) {
            $n += app(AccountsService::class)->withCompany($c->id, function (ConnectionInterface $db) use ($c, $u, $providerMessageId, $reason) {
                $last = $db->selectOne("select d.notification_id from notification_deliveries d join notifications x on x.id = d.notification_id
                                         where x.recipient_user_id = ? and d.channel = 'email' and d.status = 'sent' and (?::text is null or d.provider_message_id = ?::text)
                                         order by d.attempted_at desc limit 1", [$u->id, $providerMessageId, $providerMessageId]);
                if (! $last) {
                    return 0;
                }
                $db->insert("insert into notification_deliveries (company_id, notification_id, channel, provider, provider_message_id, status, attempt, error_code, error_message, attempted_at)
                             values (?, ?, 'email', ?, ?, 'bounced', 1, 'bounce', ?, now())", [$c->id, $last->notification_id, (string) config('mail.default'), $providerMessageId, mb_substr((string) $reason, 0, 300)]);
                $bounces = (int) $db->selectOne("select count(*) as n from notification_deliveries d join notifications x on x.id = d.notification_id
                                                  where x.recipient_user_id = ? and d.channel = 'email' and d.status = 'bounced'", [$u->id])->n;
                if (! $u->email_invalid_at && $bounces >= (int) LegalParams::number('max_bounces', 3)) {
                    DB::connection('platform')->update('update users set email_invalid_at = now() where id = ? and email_invalid_at is null', [$u->id]);
                    Notify::users(Notify::roles(['account_admin']), 'not.email_invalid', 'NOT', $u->id, 'Correo inválido de un usuario',
                        "El correo de {$u->full_name} rebotó {$bounces} veces y quedó marcado como inválido: actualízalo en Usuarios.", '/configuracion/usuarios', 'normal',
                        'not.email_invalid:'.$u->id, $c->id);
                }

                return 1;
            });
        }

        return $n;
    }

    // ---------------------------------------------------------------- WhatsApp

    private function whatsapp(ConnectionInterface $db, string $company, string $front): int
    {
        $sent = 0;
        $rows = $db->select(
            "select n.id, n.event_code, n.recipient_user_id, n.recipient_worker_id, n.subject_type, n.subject_id, n.title, n.body, n.link, n.priority
               from notifications n
              where n.company_id = ? and n.deleted_at is null and coalesce(n.scheduled_for, n.created_at) > now() - interval '".self::WINDOW."'
                and coalesce(n.scheduled_for, n.created_at) <= now()
                and (n.priority = 'critical' or n.event_code = any(?::text[]))
                and not exists (select 1 from notification_deliveries d where d.notification_id = n.id and d.channel = 'whatsapp')
              order by n.created_at limit 200",
            [$company, '{'.implode(',', self::WHATSAPP_EVENTS).'}']
        );
        foreach ($rows as $n) {
            if ($this->resolved($db, $company, $n, 'whatsapp')) {
                continue;
            }
            $ok = $this->allowed($db, $n->event_code, 'whatsapp', $n->priority);
            if ($ok === null) {
                continue;
            }
            if ($ok === false) {
                $this->record($db, $company, $n->id, 'whatsapp', 'suppressed', null, 'rule_off', 'La empresa desactivó este canal para este aviso.');

                continue;
            }
            $phone = $this->phoneFor($db, $company, $n->recipient_user_id, $n->recipient_worker_id, $n->event_code, $n->priority === 'critical');
            if (! $phone) {
                $this->record($db, $company, $n->id, 'whatsapp', 'suppressed', null, 'no_opt_in', 'Sin aceptación de WhatsApp o sin celular.');

                continue;
            }
            [$template, $params] = $this->message($db, $company, $n, $front);
            if (! $template) {
                $this->record($db, $company, $n->id, 'whatsapp', 'suppressed', null, 'no_link', 'El enlace ya no está disponible.');

                continue;
            }
            $sent += $this->sendAndRecord($db, $company, [$n->id], $phone, $template, $params);
        }

        // Resumen diario: un mensaje por persona con la cantidad de avisos nuevos (el detalle, en la app). También al trabajador
        // sin usuario (p. ej. M-EPP §10 «EPP por reponer» → trabajador por WhatsApp), con su celular y su aceptación.
        $digest = $db->select(
            "select n.recipient_user_id as user_id, case when n.recipient_user_id is null then n.recipient_worker_id end as worker_id, array_agg(n.id::text) as ids, count(*) as total
               from notifications n
              where n.company_id = ? and n.deleted_at is null and (n.recipient_user_id is not null or n.recipient_worker_id is not null) and n.priority <> 'critical'
                and coalesce(n.scheduled_for, n.created_at) > now() - interval '".self::WINDOW."' and coalesce(n.scheduled_for, n.created_at) <= now() and n.event_code = any(?::text[])
                and not exists (select 1 from notification_deliveries d where d.notification_id = n.id and d.channel = 'whatsapp')
              group by 1, 2",
            [$company, '{'.implode(',', self::DIGEST_EVENTS).'}']
        );
        foreach ($digest as $g) {
            $ids = str_getcsv(trim((string) $g->ids, '{}'));
            $phone = $this->phoneFor($db, $company, $g->user_id, $g->worker_id, 'sst.digest');
            if (! $phone) {
                foreach ($ids as $id) {
                    $this->record($db, $company, $id, 'whatsapp', 'suppressed', null, 'no_opt_in', 'Sin aceptación de WhatsApp o sin celular.');
                }

                continue;
            }
            $name = $g->user_id ? $db->selectOne('select full_name from users where id = ?', [$g->user_id])?->full_name
                : $db->selectOne('select first_name as full_name from workers where id = ?', [$g->worker_id])?->full_name;
            $first = explode(' ', trim((string) $name))[0] ?: 'Hola';
            $url = $front.($g->user_id ? '/inicio' : '/mi');
            [$template, $params] = $this->wa->template('digest')
                ? [$this->wa->template('digest'), [$first, (string) $g->total, $url]]
                : [$this->wa->template('alert'), ["{$g->total} alerta(s) SST para hoy", 'Revisa los vencimientos y pendientes en EscudoSST.', $url]];
            $sent += $this->sendAndRecord($db, $company, $ids, $phone, (string) $template, $params);
        }

        return $sent;
    }

    /** @return array{0: ?string, 1: list<string>} plantilla y variables */
    private function message(ConnectionInterface $db, string $company, object $n, string $front): array
    {
        $alert = $this->wa->template('alert');
        if ($n->event_code === 'com.vote_link') {
            $r = $db->selectOne('select r.vote_token_enc, r.has_voted, e.title from election_roll r join elections e on e.id = r.election_id where r.id = ?', [$n->subject_id]);
            $token = null;
            try {
                $token = $r && ! $r->has_voted && $r->vote_token_enc ? FieldCipher::decrypt($r->vote_token_enc) : null;
            } catch (Throwable) {
                $token = null;
            }
            if (! $token) {
                return [null, []];
            }
            $url = "{$front}/votar/{$company}/{$token}";

            return $this->wa->template('vote') ? [$this->wa->template('vote'), [(string) $r->title, $url]] : [$alert, [$n->title, 'Vota con tu enlace personal (no lo compartas).', $url]];
        }
        $url = $front.($n->link ?: '/inicio');
        if ($n->event_code === 'act.report_closed' && $this->wa->template('report')) {
            $code = $db->selectOne('select code from substandard_reports where id = ?', [$n->subject_id])?->code ?? '';

            return [$this->wa->template('report'), [$code, $url]];
        }

        return [$alert, [$n->title, mb_substr((string) $n->body, 0, 300), $url]];
    }

    private function sendAndRecord(ConnectionInterface $db, string $company, array $ids, string $phone, string $template, array $params): int
    {
        $r = $this->wa->sendTemplate($phone, $template, $params);
        foreach ($ids as $id) {
            $this->record($db, $company, $id, 'whatsapp', $r['ok'] ? 'sent' : 'failed', $r['id'], $r['ok'] ? null : $r['code'], $r['error']);
        }

        return $r['ok'] ? 1 : 0;
    }

    /**
     * Celular de WhatsApp de quien recibe, solo si aceptó el canal (trabajador con whatsapp_opt_in y celular) y no lo
     * desactivó en sus preferencias. Para un usuario se usa el trabajador vinculado en esta empresa.
     * Decisión 22/12: un aviso crítico pasa por encima del interruptor personal (igual que en el correo), pero nunca de la
     * aceptación de WhatsApp del trabajador (whatsapp_opt_in): sin ese consentimiento no se le escribe por WhatsApp.
     */
    private function phoneFor(ConnectionInterface $db, string $company, ?string $user, ?string $worker, string $event, bool $critical = false): ?string
    {
        if ($user && ! $critical && $this->optedOut($db, $company, $user, 'whatsapp', $event)) {
            return null;
        }
        $w = $worker
            ? $db->selectOne('select phone_e164, whatsapp_opt_in from workers where id = ? and deleted_at is null', [$worker])
            : ($user ? $db->selectOne(
                "select w.phone_e164, w.whatsapp_opt_in from workers w
                  where w.deleted_at is null and w.status <> 'terminated' and (w.user_id = ?
                     or w.id in (select m.worker_id from memberships m where m.user_id = ? and m.company_id = ? and m.status = 'active' and m.deleted_at is null))
                  order by w.whatsapp_opt_in desc limit 1", [$user, $user, $company]) : null);
        if (! $w || ! $w->whatsapp_opt_in || ! $w->phone_e164) {
            return null;
        }
        try {
            $phone = FieldCipher::decrypt($w->phone_e164);
        } catch (Throwable) {
            $phone = $w->phone_e164;   // dato antiguo sin cifrar
        }

        return WhatsAppCloud::normalize($phone);
    }

    /** ¿Desactivó ese canal para todo («*») o para el módulo del aviso? */
    private function optedOut(ConnectionInterface $db, string $company, string $user, string $channel, string $event): bool
    {
        $module = strtolower(explode('.', $event)[0]);

        return (bool) $db->selectOne(
            "select 1 as ok from user_notification_prefs where company_id = ? and user_id = ? and channel = ? and not enabled and deleted_at is null
                and event_category in ('*', ?, ?)",
            [$company, $user, $channel, $module, $event]
        );
    }

    /**
     * Respuesta al reportante (M-ACT §10 «Reporte cerrado → reportante con contacto»): al cerrarse un reporte con
     * reportante identificado (trabajador o usuario), se le deja un aviso; el reparto lo hace whatsapp().
     */
    private function reportFeedback(ConnectionInterface $db, string $company): void
    {
        $rows = $db->select(
            "select id, code, reporter_user_id, reporter_worker_id from substandard_reports
              where deleted_at is null and status = 'closed' and closed_at > now() - interval '2 days' and not is_anonymous
                and (reporter_user_id is not null or reporter_worker_id is not null)"
        );
        foreach ($rows as $r) {
            $to = $r->reporter_user_id ?: $r->reporter_worker_id;
            $db->insert(
                "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                 values (?, 'act.report_closed', 'substandard_reports', ?, ?, ?, ?, ?, ?, 'normal', ?) on conflict do nothing",
                [$company, $r->id, $r->reporter_user_id, $r->reporter_user_id ? null : $r->reporter_worker_id, "Tu reporte {$r->code} fue atendido",
                    'Gracias por reportar: el acto o la condición que informaste ya fue corregido y el reporte quedó cerrado.',
                    $r->reporter_user_id ? "/m/act?t=substandard_reports&open={$r->id}" : '/inicio', "act.report_closed:{$r->id}:{$to}"]
            );
        }
        // Quien reportó por QR sin cuenta y dejó su celular: el aviso le llega por WhatsApp con el enlace de seguimiento
        // (solo muestra el estado, RN-ACT-09). Se envía una vez (feedback_sent_at).
        if (! $this->wa->ready() || ! $this->wa->template('report')) {
            return;
        }
        $guests = $db->select(
            "select id, code, reporter_contact from substandard_reports
              where deleted_at is null and status = 'closed' and closed_at > now() - interval '2 days' and not is_anonymous and feedback_sent_at is null
                and reporter_user_id is null and reporter_worker_id is null and coalesce(reporter_contact, '') <> ''"
        );
        foreach ($guests as $g) {
            $contact = (string) RecordsService::decryptValue($g->reporter_contact);   // [CIFRADO EN APLICACIÓN]
            $phone = str_contains($contact, '·') ? trim((string) Str::afterLast($contact, '·')) : $contact;
            if (! WhatsAppCloud::normalize($phone)) {
                $db->update('update substandard_reports set feedback_sent_at = now() where id = ?', [$g->id]);   // sin celular válido: no se reintenta

                continue;
            }
            $r = $this->wa->sendTemplate($phone, $this->wa->template('report'), [$g->code, ReportPointController::trackUrl($company, $g->code)]);
            if ($r['ok']) {
                $db->update('update substandard_reports set feedback_sent_at = now() where id = ?', [$g->id]);
            }
        }
    }

    /** M-NOT §9: el registro ya se resolvió antes del envío (dejó de cumplir la condición de su alerta) → envío cancelado. */
    private function resolved(ConnectionInterface $db, string $company, object $n, string $channel): bool
    {
        if (SstAlerts::stillPending($db, (string) $n->event_code, $n->subject_id) !== false) {
            return false;
        }
        $this->record($db, $company, $n->id, $channel, 'cancelled', null, 'resolved', 'El registro se resolvió antes del envío.');

        return true;
    }

    private function record(ConnectionInterface $db, string $company, string $notification, string $channel, string $status, ?string $messageId,
        ?string $errorCode = null, ?string $error = null, int $attempt = 1): void
    {
        $provider = $channel === 'email' ? (string) config('mail.default') : 'meta';
        $db->insert(
            'insert into notification_deliveries (company_id, notification_id, channel, provider, provider_message_id, status, attempt, error_code, error_message, attempted_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, now())',
            [$company, $notification, $channel, $provider, $messageId, $status, $attempt, $errorCode, $error !== null ? mb_substr($error, 0, 300) : null]
        );
        if ($status === 'failed') {
            $this->providerFailure($db, $channel, $provider, (string) $error);
        }
    }

    /** M-NOT §10: si los últimos provider_failure_threshold envíos de un proveedor fallaron, un correo al dueño de la plataforma (uno por día). */
    private function providerFailure(ConnectionInterface $db, string $channel, string $provider, string $error): void
    {
        try {
            $n = max(1, (int) LegalParams::number('provider_failure_threshold', 5));
            $last = array_column($db->select('select status from notification_deliveries where channel = ? and provider = ? and status in (\'sent\', \'failed\') order by attempted_at desc limit ?',
                [$channel, $provider, $n]), 'status');
            $key = "provider-failure:{$channel}:{$provider}:".date('Ymd');
            if (count($last) < $n || in_array('sent', $last, true) || ! Cache::add($key, 1, now()->addDay())) {
                return;
            }
            foreach (DB::connection('platform')->select("select email, full_name from users where is_platform_staff and platform_role = 'owner' and deleted_at is null and status = 'active'") as $o) {
                app(MailChannel::class)->send($o->email, new AccountNoticeMail(explode(' ', (string) $o->full_name)[0], 'Falla persistente de un proveedor de avisos',
                    "Los últimos {$n} envíos por ".($channel === 'email' ? 'correo' : 'WhatsApp')." ({$provider}) fallaron. Último error: ".mb_substr($error, 0, 200)));
            }
        } catch (Throwable) {
        }
    }

    /** Para quien emite credenciales de voto: deja el aviso que lleva el enlace personal por WhatsApp (si está en vivo). */
    public static function queueVoteLinks(string $company, array $rollIds): void
    {
        if (! $rollIds || ! app(MessagingChannel::class)->ready()) {
            return;
        }
        foreach (DB::select(
            'select r.id, r.worker_id, r.vote_token_issued_at, e.title, e.id as election_id from election_roll r join elections e on e.id = r.election_id
              where r.id = any(?::uuid[]) and not r.excluded and not r.has_voted and r.vote_token_enc is not null',
            ['{'.implode(',', $rollIds).'}']) as $r) {
            DB::insert(
                "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                 values (?, 'com.vote_link', 'election_roll', ?, ?, ?, ?, '/inicio', 'high', ?) on conflict do nothing",
                [$company, $r->id, $r->worker_id, 'Tu enlace para votar por el Comité SST', "Elección «{$r->title}»: vota con tu enlace personal.",
                    'com.vote_link:'.$r->id.':'.strtotime((string) $r->vote_token_issued_at).':'.$r->worker_id]
            );
        }
    }
}
