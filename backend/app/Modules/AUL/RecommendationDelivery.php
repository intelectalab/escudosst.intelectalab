<?php

namespace App\Modules\AUL;

use App\Core\Contracts\MailChannel;
use App\Core\Contracts\MessagingChannel;
use App\Core\Support\FieldCipher;
use App\Modules\Consultora\MailBrand;
use App\Modules\NOT\WhatsAppCloud;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * M-AUL §10 «Curso recomendado» (app, correo y WhatsApp) y RN-AUL-28/29/30; M-VTA RN-VTA-22 (campañas). Cada pocos minutos
 * (escudo:aul-recommendations-deliver) publica en el portal las recomendaciones aprobadas (M-AUL §9 approved → sent; al
 * trabajador le llega el aviso en la app) y envía por correo o WhatsApp las recomendaciones publicadas («enviadas») cuyo canal es
 * correo o WhatsApp; el límite de envíos ya se aplicó al crearlas (las que lo superan nacen solo para el portal). Al enviar:
 *  - Participante externo o representante de una empresa compradora: solo con consentimiento de publicidad vigente
 *    (RN-AUL-29); el mensaje lleva el enlace para darse de baja, que retira ese consentimiento.
 *  - Trabajador: la recomendación de un curso exigido por su puesto o de una recapacitación es comunicación de capacitación
 *    (RN-AUL-30) y sale aunque se haya dado de baja; las demás respetan sus preferencias de notificación y su baja, y llevan
 *    el enlace para darse de baja. Por WhatsApp solo si lo aceptó (whatsapp_opt_in) y tiene celular.
 *  - WhatsApp solo con la API Cloud de Meta en vivo y la plantilla «template_recommendation» (marketing) configurada en
 *    Proveedores y claves; la de capacitación obligatoria usa la plantilla de alerta. Sin eso no se envía nada por WhatsApp:
 *    la recomendación queda en el portal.
 * Cada recomendación se intenta una vez: channels_sent guarda el canal si salió y delivery_note el motivo si no. Ningún
 * texto lleva datos médicos (RN-AUL-27).
 */
final class RecommendationDelivery
{
    /** RN-AUL-30: recomendaciones a trabajadores que son comunicación de capacitación (no de publicidad). */
    public const MANDATORY = ['matrix_gap', 'certificate_expiring'];

    private ?MessagingChannel $wa = null;

    public function __construct(private AccountsService $accounts) {}

    /** @return array{email: int, whatsapp: int} */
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
        $out = ['email' => 0, 'whatsapp' => 0];
        if (! $db->selectOne("select 1 as ok from feature_flags where module_code = 'AUL' and mode = 'enabled' and deleted_at is null")) {
            return $out;
        }
        $this->publishApproved($db, $company);
        $rows = $db->select(
            "select r.id, r.course_id, r.course_offer_id, r.worker_id, r.external_learner_id, r.buyer_company_ruc, r.reason_code, r.message, r.channel,
                    c.title as course_title,
                    coalesce((select o.slug from course_offers o where o.id = r.course_offer_id and o.deleted_at is null and o.status = 'published'),
                             (select o.slug from course_offers o where o.course_id = r.course_id and o.deleted_at is null and o.status = 'published' order by o.created_at desc limit 1)) as offer_slug
               from course_recommendations r join courses c on c.id = r.course_id
              where r.deleted_at is null and r.status in ('sent', 'viewed', 'clicked') and r.channel in ('email', 'whatsapp')
                and r.delivery_attempted_at is null and r.sent_at > now() - interval '3 days'
              order by r.sent_at limit 200");
        if (! $rows) {
            return $out;
        }
        $this->wa = app(MessagingChannel::class);
        $front = rtrim((string) config('escudo.frontend_url'), '/');
        $co = $db->selectOne('select coalesce(trade_name, legal_name) as name, coalesce(catalog_slug, id::text) as slug from companies where id = ?', [$company]);
        foreach ($rows as $r) {
            try {
                [$ok, $note] = $this->deliver($db, $company, (string) ($co->name ?? 'tu empresa'), (string) ($co->slug ?? $company), $front, $r);
            } catch (Throwable $e) {
                report($e);
                [$ok, $note] = [false, 'Error al enviar: '.mb_substr($e->getMessage(), 0, 200)];
            }
            $db->update('update course_recommendations set channels_sent = case when ? then array[?::text] else channels_sent end, delivery_attempted_at = now(), delivery_note = ?, updated_at = now() where id = ?',
                [$ok ? 'true' : 'false', $r->channel, $ok ? null : $note, $r->id]);
            if ($ok) {
                $out[$r->channel]++;
            }
        }

        return $out;
    }

    /** M-AUL §9: las aprobadas pasan a «enviada» (publicadas en el portal); el trabajador recibe el aviso «Curso recomendado» en la app. */
    private function publishApproved(ConnectionInterface $db, string $company): void
    {
        $rows = $db->select("update course_recommendations r set status = 'sent', sent_at = now(), updated_at = now()
                               from courses c where c.id = r.course_id and r.deleted_at is null and r.status = 'approved'
                             returning r.id, r.worker_id, r.message, c.title as course_title");
        foreach ($rows as $r) {
            if ($r->worker_id) {
                $db->insert('insert into notifications (company_id, event_code, subject_type, subject_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) on conflict do nothing',
                    [$company, 'aul.course_recommended', 'AUL', $r->id, $r->worker_id, 'Curso recomendado: '.$r->course_title, mb_substr(trim((string) $r->message) ?: "Te recomendamos el curso «{$r->course_title}».", 0, 500), '/m/aul', 'normal', 'aul-rec:'.$r->id]);
            }
        }
    }

    /** @return array{0: bool, 1: ?string} enviado y, si no, el motivo */
    private function deliver(ConnectionInterface $db, string $company, string $companyName, string $catalog, string $front, object $r): array
    {
        $who = $this->recipient($db, $company, $r);
        if (is_string($who)) {
            return [false, $who];
        }
        $courseUrl = $r->worker_id || ! $r->offer_slug ? $front.'/m/aul' : "{$front}/cursos/{$catalog}/{$r->offer_slug}";
        $unsubscribe = $who['baja'] ? $front.'/recomendaciones/baja/'.RecommendationOptOut::token($company, $r->id) : null;
        $reason = trim((string) $r->message) ?: "Te recomendamos el curso «{$r->course_title}».";

        if ($r->channel === 'email') {
            if (! $who['email']) {
                return [false, 'Sin correo.'];
            }
            MailBrand::use($company);
            app(MailChannel::class)->send($who['email'], new RecommendationMail($who['name'], $companyName, (string) $r->course_title, $reason, $courseUrl, $unsubscribe));

            return [true, null];
        }
        if (! $this->wa->ready()) {
            return [false, 'WhatsApp no está configurado: quedó en el portal.'];
        }
        if (! $who['phone']) {
            return [false, 'Sin celular o sin aceptación de WhatsApp.'];
        }
        if ($unsubscribe) {
            $tpl = $this->wa->template('recommendation');
            if (! $tpl) {
                return [false, 'Falta la plantilla de WhatsApp para recomendaciones: quedó en el portal.'];
            }
            $res = $this->wa->sendTemplate($who['phone'], $tpl, [(string) $r->course_title, $reason, $courseUrl, $unsubscribe]);
        } else {
            $res = $this->wa->sendTemplate($who['phone'], (string) $this->wa->template('alert'), ['Curso recomendado: '.$r->course_title, $reason, $courseUrl]);
        }

        return $res['ok'] ? [true, null] : [false, 'WhatsApp: '.mb_substr((string) $res['error'], 0, 200)];
    }

    /**
     * Destinatario con su contacto, o el motivo por el que no se le envía.
     *
     * @return array{name: string, email: ?string, phone: ?string, baja: bool}|string
     */
    private function recipient(ConnectionInterface $db, string $company, object $r): array|string
    {
        if ($r->worker_id) {
            $w = $db->selectOne("select w.full_name, w.user_id, w.phone_e164, w.whatsapp_opt_in, w.recommendation_opt_out_at, u.email, u.email_invalid_at
                                   from workers w left join users u on u.id = w.user_id and u.deleted_at is null
                                  where w.id = ? and w.deleted_at is null and w.status = 'active'", [$r->worker_id]);
            if (! $w) {
                return 'El trabajador ya no está activo.';
            }
            $mandatory = in_array($r->reason_code, self::MANDATORY, true);
            if (! $mandatory) {
                if ($w->recommendation_opt_out_at) {
                    return 'Se dio de baja de las recomendaciones de cursos.';
                }
                if ($w->user_id && $db->selectOne("select 1 as ok from user_notification_prefs where company_id = ? and user_id = ? and channel = ? and not enabled and deleted_at is null
                                                    and event_category in ('*', 'aul', 'aul.course_recommended')", [$company, $w->user_id, $r->channel])) {
                    return 'Desactivó estos avisos en sus preferencias.';
                }
            }

            return ['name' => explode(' ', (string) $w->full_name)[0] ?: 'Hola', 'email' => $w->email && ! $w->email_invalid_at ? $w->email : null,
                'phone' => $w->whatsapp_opt_in ? $this->phone($w->phone_e164) : null, 'baja' => ! $mandatory];
        }
        $l = $r->external_learner_id
            ? $db->selectOne("select first_name, email, phone_e164, marketing_consent from external_learners where id = ? and deleted_at is null and status = 'active'", [$r->external_learner_id])
            // Empresa compradora: su representante (quien gestiona sus cupos), con su propio consentimiento.
            : $db->selectOne("select xl.first_name, xl.email, xl.phone_e164, xl.marketing_consent from course_licenses cl
                                join external_learners xl on xl.user_id = cl.manager_user_id and xl.deleted_at is null and xl.status = 'active'
                               where cl.buyer_ruc = ? and cl.deleted_at is null order by xl.marketing_consent desc, cl.created_at desc limit 1", [$r->buyer_company_ruc]);
        if (! $l) {
            return $r->buyer_company_ruc ? 'La empresa compradora no tiene representante con cuenta.' : 'El participante ya no está activo.';
        }
        if (! $l->marketing_consent) {
            return 'Sin consentimiento de publicidad: quedó en el portal.';
        }

        return ['name' => (string) $l->first_name ?: 'Hola', 'email' => filter_var($l->email, FILTER_VALIDATE_EMAIL) ? $l->email : null,
            'phone' => $this->phone($l->phone_e164), 'baja' => true];
    }

    private function phone(?string $enc): ?string
    {
        if (! $enc) {
            return null;
        }
        try {
            $phone = FieldCipher::decrypt($enc);
        } catch (Throwable) {
            $phone = $enc;   // dato antiguo sin cifrar
        }

        return WhatsAppCloud::normalize($phone);
    }
}
