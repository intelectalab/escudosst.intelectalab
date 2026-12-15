<?php

namespace App\Modules\WEB\Services;

use App\Modules\SUS\Services\AccountsService;
use App\Modules\WEB\Http\Controllers\PartnersController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * RN-WEB-48 y §9 de M-WEB (referrals: registered → trial → customer; registered / trial / customer → cancelled): las
 * transiciones las disparan los eventos de M-SUS, no el partner.
 *  - customer: la cuenta tiene una suscripción pagada y vigente (estado «active»); fija converted_at.
 *  - cancelled: ninguna suscripción de la cuenta sigue en curso (todas «cancelled» o con la prueba vencida).
 * Se llama después de cada cambio de estado de una suscripción (pago, cambio desde el panel, baja del cliente) y, por si
 * alguno se pierde, una vez por hora para todas las cuentas con referidos abiertos. Nunca rompe el flujo de SUS.
 */
final class ReferralLifecycle
{
    public static function syncAccount(?string $accountId): int
    {
        if (! $accountId) {
            return 0;
        }
        try {
            $db = DB::connection('platform');
            $state = $db->selectOne(
                "select bool_or(s.status = 'active') as paid,
                        bool_and(s.status in ('cancelled', 'trial_expired')) as ended
                   from subscriptions s join companies c on c.id = s.company_id
                  where c.account_id = ? and s.deleted_at is null and c.deleted_at is null", [$accountId]);
            if (! $state || ($state->paid === null && $state->ended === null)) {
                return 0;
            }
            $changed = [];
            if ($state->paid) {
                $changed = $db->select(
                    "update referrals set status = 'customer', converted_at = coalesce(converted_at, now()), updated_at = now()
                      where account_id = ? and status in ('registered', 'trial') and deleted_at is null returning id, 'customer' as status", [$accountId]);
            } elseif ($state->ended) {
                $changed = $db->select(
                    "update referrals set status = 'cancelled', cancelled_reason = coalesce(cancelled_reason, 'La cuenta dio de baja su suscripción o venció su prueba.'), updated_at = now()
                      where account_id = ? and status in ('registered', 'trial', 'customer') and deleted_at is null returning id, 'cancelled' as status", [$accountId]);
            }
            foreach ($changed as $r) {
                app(AccountsService::class)->audit(null, 'referral_status', 'referrals', $r->id, ['to' => $r->status, 'source' => 'SUS']);
                PartnersController::notifyReferral($r->id);
            }

            return count($changed);
        } catch (\Throwable $e) {
            Log::warning('No se pudo actualizar el referido de la cuenta', ['account_id' => $accountId, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    public static function syncAll(): int
    {
        $n = 0;
        foreach (DB::connection('platform')->select("select distinct account_id from referrals where account_id is not null and status <> 'cancelled' and deleted_at is null") as $r) {
            $n += self::syncAccount($r->account_id);
        }

        return $n;
    }
}
