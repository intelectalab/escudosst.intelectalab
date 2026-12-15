<?php

namespace App\Core\Support;

use Illuminate\Support\Facades\DB;

/**
 * Avisos del proveedor de correo (Panel › Proveedores y claves › Correo saliente): el webhook de Elastic Email y sus
 * marcas avisa rebotes, quejas y bajas. Un rebote temporal (buzón lleno, servidor ocupado, demora) no se guarda: el
 * proveedor reintenta. Lo guardado deja fuera ese correo del boletín hasta que el Dueño lo quite.
 */
final class EmailSuppressions
{
    /** Categorías de error de Elastic Email que son pasajeras (no son rebote permanente). */
    private const TRANSIENT = ['greylisted', 'throttled', 'timeout', 'connectionproblem', 'connectionterminated', 'notdelivered',
        'manualcancel', 'unknown', 'notdeliveredcancelled', 'deliverydelayed', 'retry'];

    /** Clave que va en la dirección del webhook: no se guarda, sale de la llave de la aplicación. */
    public static function token(): string
    {
        return substr(hash_hmac('sha256', 'email-webhook', (string) config('app.key')), 0, 40);
    }

    public static function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/webhooks/email/'.self::token();
    }

    /**
     * Traduce el estado del proveedor a un motivo, o null si el aviso no interesa (enviado, abierto, clic, rebote temporal).
     */
    public static function reasonFor(string $status, ?string $category): ?string
    {
        $s = strtolower(preg_replace('/[^a-z]/i', '', $status));
        $c = strtolower(preg_replace('/[^a-z]/i', '', (string) $category));

        return match (true) {
            in_array($s, ['unsubscribed', 'unsubscribe'], true) => 'unsubscribe',
            in_array($s, ['abusereport', 'complaint', 'complained', 'spam'], true) => 'complaint',
            in_array($s, ['error', 'bounce', 'bounced', 'hardbounce'], true) => in_array($c, self::TRANSIENT, true) ? null : 'bounce',
            default => null,
        };
    }

    /** Guarda o suma el aviso. Una queja o baja también da de baja al suscriptor del boletín. */
    public static function record(string $email, string $reason, ?string $category, ?string $messageId): void
    {
        $email = mb_strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $db = DB::connection('platform');
        $db->statement(
            'insert into email_suppressions (email, reason, category, provider_message_id) values (?, ?, ?, ?)
             on conflict (email) do update set reason = excluded.reason, category = excluded.category,
                 provider_message_id = coalesce(excluded.provider_message_id, email_suppressions.provider_message_id),
                 events = email_suppressions.events + 1, last_at = now(), cleared_at = null, cleared_by = null',
            [$email, $reason, $category !== null ? mb_substr($category, 0, 80) : null, $messageId !== null ? mb_substr($messageId, 0, 120) : null]
        );
        if ($reason !== 'bounce') {
            $db->update("update newsletter_subscribers set status = 'unsubscribed', unsubscribed_at = now()
                          where email = ? and status in ('pending', 'confirmed') and deleted_at is null", [$email]);
        }
    }
}
