<?php

namespace App\Modules\SUS\Services;

use App\Core\Contracts\MailChannel;
use App\Core\Support\SystemPulse;
use App\Modules\SUS\Mail\SubscriptionNoticeMail;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisos de la suscripción al cliente, por dos canales:
 *  - En el sistema: una fila en notifications por cada destinatario (campana del menú superior).
 *  - Por correo.
 *
 * Destinatarios: administradores de cuenta y Jefes SST activos de la empresa. Por correo van los
 * administradores (o, si no hay, los Jefes SST) y el correo de facturación de la cuenta.
 * Un correo que falla no detiene el proceso: queda en el registro de la aplicación.
 */
class SubscriptionNotifier
{
    public const RECIPIENT_ROLES = ['account_admin', 'sst_manager'];

    public function __construct(private readonly AccountsService $accounts) {}

    /**
     * @param  object  $sub  fila de subscriptions con company_id, company_name, plan_name, billing_email
     * @param  string  $kind  reminder | trial_reminder | past_due | trial_expired | blocked | paid
     * @return int destinatarios avisados en el sistema
     */
    public function notify(object $sub, string $kind, array $data, string $dedupeKey): int
    {
        [$title, $body, $tone, $priority] = $this->message($sub, $kind, $data);
        $link = '/inicio';

        $recipients = $this->accounts->withCompany($sub->company_id, fn (ConnectionInterface $db) => $db->select(
            "select u.id, u.full_name, u.email, coalesce(r.base_role_code, r.code) as role
               from memberships m join roles r on r.id = m.role_id join users u on u.id = m.user_id
              where m.company_id = ? and m.status = 'active' and m.deleted_at is null and u.deleted_at is null
                and coalesce(r.base_role_code, r.code) = any(?::text[])",
            [$sub->company_id, '{'.implode(',', self::RECIPIENT_ROLES).'}']
        ));

        // En el sistema (una vez por persona y aviso).
        $this->accounts->withCompany($sub->company_id, function (ConnectionInterface $db) use ($sub, $recipients, $kind, $title, $body, $link, $priority, $dedupeKey, $data) {
            foreach ($recipients as $r) {
                // La clave única de avisos es por empresa: lleva el destinatario para que cada persona reciba el suyo.
                $key = "{$dedupeKey}:{$r->id}";
                $exists = $db->selectOne('select 1 from notifications where company_id = ? and dedupe_key = ? and deleted_at is null',
                    [$sub->company_id, $key]);
                if (! $exists) {
                    $db->insert(
                        "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, due_at, dedupe_key)
                         values (?, ?, 'subscriptions', ?, ?, ?, ?, ?, ?, ?, ?)",
                        [$sub->company_id, 'subscription.'.$kind, $sub->id, $r->id, $title, $body, $link, $priority, $data['end'] ?? null, $key]
                    );
                }
            }
        });

        // Por correo.
        $admins = array_filter($recipients, fn ($r) => $r->role === 'account_admin');
        $mailTo = $admins ?: $recipients;
        $emails = [];
        foreach ($mailTo as $r) {
            $emails[strtolower($r->email)] = $r->full_name;
        }
        if (! empty($sub->billing_email) && ! isset($emails[strtolower($sub->billing_email)])) {
            $emails[strtolower($sub->billing_email)] = $sub->company_name;
        }
        $url = rtrim(config('escudo.frontend_url'), '/').'/login';
        foreach ($emails as $email => $name) {
            try {
                app(MailChannel::class)->send($email, new SubscriptionNoticeMail($name, $title, $body, $tone, $url));
            } catch (Throwable $e) {
                Log::warning('No se pudo enviar el aviso de suscripción', ['to' => $email, 'kind' => $kind, 'error' => $e->getMessage()]);
                SystemPulse::mailFailed($e->getMessage());
            }
        }

        // M-SUS §10: «Pago vencido» también al dueño de la plataforma, por correo. Sale una sola vez: al pasar a past_due.
        if ($kind === 'past_due') {
            $this->notifyOwners($sub, $data['end'] ?? null);
        }

        return count($recipients);
    }

    private function notifyOwners(object $sub, ?string $end): void
    {
        $owners = DB::connection('platform')->select(
            "select email, full_name from users where is_platform_staff and platform_role = 'owner' and status = 'active' and deleted_at is null"
        );
        $url = rtrim(config('escudo.frontend_url'), '/').'/plataforma/cuentas/'.$sub->company_id;
        $title = "Pago vencido: {$sub->company_name}";
        $body = "El periodo del plan {$sub->plan_name} de {$sub->company_name}".($end ? ' terminó el '.$this->date($end) : ' terminó')
            .' y no hay pago registrado. La cuenta pasó a pago pendiente.';
        foreach ($owners as $o) {
            try {
                app(MailChannel::class)->send($o->email, new SubscriptionNoticeMail(explode(' ', (string) $o->full_name)[0], $title, $body, 'warning', $url));
            } catch (Throwable $e) {
                Log::warning('No se pudo avisar al dueño el pago vencido', ['to' => $o->email, 'error' => $e->getMessage()]);
                SystemPulse::mailFailed($e->getMessage());
            }
        }
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} título, cuerpo, tono del correo, prioridad */
    private function message(object $sub, string $kind, array $data): array
    {
        $company = $sub->company_name;
        $end = isset($data['end']) ? $this->date($data['end']) : '';
        $days = $data['days'] ?? null;

        return match ($kind) {
            'reminder' => [
                $days === 0 ? "Tu plan {$sub->plan_name} vence hoy" : "Tu plan {$sub->plan_name} vence en {$days} ".($days === 1 ? 'día' : 'días'),
                "El periodo de {$company} termina el {$end}. Registra tu pago para seguir usando EscudoSST sin interrupciones. Si ya pagaste, envía el comprobante al equipo de EscudoSST.",
                $days === 0 ? 'danger' : 'warning',
                $days === 0 ? 'high' : 'normal',
            ],
            'trial_reminder' => [
                $days === 0 ? 'Tu prueba gratuita termina hoy' : "Tu prueba gratuita termina en {$days} ".($days === 1 ? 'día' : 'días'),
                "La prueba de {$company} termina el {$end}. Contrata un plan para seguir registrando; tus datos se conservan.",
                $days === 0 ? 'danger' : 'info',
                $days === 0 ? 'high' : 'normal',
            ],
            'past_due' => [
                'Tu suscripción venció: pago pendiente',
                "El periodo de {$company} terminó el {$end}. Puedes seguir trabajando hasta el ".$this->date($data['grace_until']).'; si para entonces no se registra el pago, la cuenta quedará en solo lectura.',
                'danger',
                'high',
            ],
            'trial_expired' => [
                'Terminó tu prueba gratuita',
                "La prueba de {$company} terminó el {$end}. La cuenta quedó en solo lectura: puedes ver y descargar tus registros. Contrata un plan para volver a registrar.",
                'danger',
                'high',
            ],
            'blocked' => [
                'Tu cuenta quedó en solo lectura',
                "No se registró el pago de {$company} dentro del plazo. Puedes ver y descargar tus registros, pero no crear ni editar. Se desbloquea al momento en que se registre el pago.",
                'danger',
                'critical',
            ],
            'cancel_requested' => [
                'Baja de la suscripción programada',
                "Se pidió dar de baja la suscripción de {$company}. Sigue activa hasta el {$end}; luego quedará en solo lectura y exportación. Puedes revertirla antes de esa fecha en Configuración › Mi suscripción.",
                'warning',
                'high',
            ],
            'cancel_reverted' => [
                'Se revirtió la baja de la suscripción',
                "La suscripción de {$company} sigue activa: se anuló la baja programada. El periodo actual termina el {$end}.",
                'success',
                'normal',
            ],
            'cancelled' => [
                'Tu suscripción terminó',
                "La suscripción de {$company} terminó el {$end}. La cuenta quedó en solo lectura: puedes ver y descargar tus registros"
                    .(! empty($data['retention_until']) ? ' hasta el '.$this->date($data['retention_until']).'; después se borrarán los datos según la política de conservación.' : '.')
                    .' Para volver a registrar, contrata un plan.',
                'danger',
                'critical',
            ],
            'retention_notice' => [
                'Se borrarán los datos personales de tu empresa',
                "La conservación de los datos de {$company} vence el ".$this->date((string) ($data['retention_until'] ?? $data['end'] ?? 'now'))
                    .'. Después se borrarán los datos personales (nombres, documentos, contactos, fotos y archivos) y quedarán solo los registros que la ley obliga a conservar. Si necesitas tus registros, descárgalos antes de esa fecha o contrata un plan para seguir usándolos.',
                'danger',
                'critical',
            ],
            'paid' => [
                'Pago registrado: cuenta al día',
                "Registramos el pago de {$company}. Tu plan {$sub->plan_name} está activo hasta el {$end}. ¡Gracias!",
                'success',
                'normal',
            ],
        };
    }

    private function date(string $value): string
    {
        return Carbon::parse($value)->timezone('America/Lima')->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }
}
