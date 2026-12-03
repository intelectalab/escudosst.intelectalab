<?php

namespace App\Modules\AUL;

/**
 * Vista previa pública de una oferta (M-VTA SCR-VTA-03): quien edita la oferta abre la misma ficha del catálogo público
 * aunque esté en borrador, pausada o no visible, con un código firmado que vence a las 2 horas. Con el código no se
 * puede comprar: el catálogo solo muestra la ficha.
 */
final class VtaOfferPreview
{
    public const HOURS = 2;

    public static function token(string $offerId, ?int $expires = null): string
    {
        $expires ??= time() + self::HOURS * 3600;

        return $expires.'.'.substr(hash_hmac('sha256', "offer-preview:{$offerId}:{$expires}", (string) config('app.key')), 0, 32);
    }

    public static function valid(string $offerId, ?string $token): bool
    {
        if (! $token || ! preg_match('/^(\d{9,11})\.([0-9a-f]{32})$/', $token, $m) || (int) $m[1] < time()) {
            return false;
        }

        return hash_equals(self::token($offerId, (int) $m[1]), $token);
    }
}
