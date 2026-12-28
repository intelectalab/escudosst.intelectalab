<?php

namespace App\Core\Support;

use App\Modules\SUS\Services\AccountsService;
use Illuminate\Support\Facades\DB;

/**
 * Borrado al vencer la conservación (docs/10 §9; docs/04 «Eventos analíticos y mensajes del chatbot»; M-WEB RN-WEB-65 y 77).
 * Solo datos sin obligación legal de conservarse y con su parámetro vigente:
 *  - site_events y chatbot_messages: particiones mensuales (se crean por adelantado y se descartan completas al pasar
 *    web.analytics_event_retention_months y web.chatbot_retention_months); queda site_analytics_daily agregado.
 *  - chatbot_conversations: se dan de baja (sin ruta) las que empezaron antes del plazo del chatbot.
 *  - site_web_vitals: como los eventos analíticos.
 *  - cookie_consents: al vencer web.cookie_consent_validity (meses); mientras el parámetro no sea un número («por definir»)
 *    no se borra nada.
 *  - idempotency_keys: al vencer su vigencia (idempotency_key_hours).
 *  - review_snapshots: copias de reseñas al vencer (expires_at, según cache_ttl_hours del perfil).
 * Los registros SST obligatorios, la historia clínica, la bitácora y el Libro de Reclamaciones NO pasan por aquí: se
 * conservan y su purga necesita aprobación (M-AUD RN-AUD-06, docs/10 §9).
 * Cada corrida deja en la bitácora qué se borró (conteos y particiones, nunca el contenido).
 */
final class RetentionPurge
{
    public function __construct(private AccountsService $accounts) {}

    /** @return array<string, mixed> qué se borró */
    public function run(): array
    {
        $purge = DB::connection('purge');   // solo puede llamar a las funciones purge_* (migración 2026_12_31_000300)
        $platform = DB::connection('platform');
        $out = [];

        $months = [
            'site_events' => (int) LegalParams::number('web.analytics_event_retention_months', 13),
            'chatbot_messages' => (int) LegalParams::number('web.chatbot_retention_months', 12),
        ];
        foreach ($months as $table => $keep) {
            // Meses con filas en la partición por defecto (desde el más antiguo) y los dos siguientes al actual, por adelantado.
            $r = json_decode((string) $purge->selectOne('select purge_web_partitions(?, ?::int) as r', [$table, $keep])->r, true);
            $out[$table] = ['retention_months' => $keep, 'partitions' => $r['partitions'], 'dropped' => $r['dropped']];
        }

        $chat = $months['chatbot_messages'];
        $out['chatbot_conversations'] = $chat >= 1 ? $platform->update(
            'update chatbot_conversations set deleted_at = now(), path = null, updated_at = now()
              where deleted_at is null and started_at < now() - make_interval(months => ?)', [$chat]) : 0;

        $events = $months['site_events'];
        $out['site_web_vitals'] = $events >= 1 ? $platform->delete('delete from site_web_vitals where occurred_at < now() - make_interval(months => ?)', [$events]) : 0;

        $validity = LegalParams::text('web.cookie_consent_validity', '');
        if (preg_match('/^\d+$/', $validity) && (int) $validity >= 1) {
            $out['cookie_consents'] = (int) $purge->selectOne('select purge_cookie_consents(?::int) as n', [(int) $validity])->n;
        } else {
            $out['cookie_consents'] = 'parámetro web.cookie_consent_validity por definir: no se borra';
        }

        $out['idempotency_keys'] = $platform->delete('delete from idempotency_keys where expires_at < now()');

        // docs/10 §9: copias de reseñas (review_snapshots) «se borran al vencer» (expires_at = cache_ttl_hours del perfil).
        $out['review_snapshots'] = $platform->delete('delete from review_snapshots where expires_at < now()');

        $this->accounts->audit(null, 'retention_purged', 'retention', null, $out);

        return $out;
    }
}
