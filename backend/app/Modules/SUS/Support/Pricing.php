<?php

namespace App\Modules\SUS\Support;

use App\Core\Support\Soles;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * Precios por periodo. El precio de referencia de planes y complementos es MENSUAL;
 * el anual = 12 × mensual − descuento anual (parámetro sus.annual_discount_pct, 0 por defecto).
 */
final class Pricing
{
    public static function annualDiscountPct(?string $connection = null): float
    {
        $v = DB::connection($connection)->selectOne(
            "select value from legal_parameters
              where company_id is null and key = 'sus.annual_discount_pct' and deleted_at is null
                and valid_from <= current_date and (valid_to is null or valid_to >= current_date)
              order by valid_from desc limit 1"
        );

        return $v && is_numeric($v->value) ? max(0.0, min(100.0, (float) $v->value)) : 0.0;
    }

    /** Monto de UN periodo de cobro a partir del precio mensual (como número para la respuesta). Null si el precio aún no está definido. */
    public static function forPeriod(float|string|null $monthly, string $period, float|string $discountPct): ?float
    {
        $m = self::money($monthly, $period, $discountPct);

        return $m ? Soles::num($m) : null;
    }

    /** Lo mismo con Money (docs/02 §9): anual = 12 × mensual − el descuento anual, redondeado a céntimos. */
    public static function money(float|string|Money|null $monthly, string $period, float|string $discountPct): ?Money
    {
        if ($monthly === null || $monthly === '') {
            return null;
        }
        $m = Soles::of($monthly);
        if ($period !== 'annual') {
            return $m;
        }
        $year = $m->multipliedBy(12);

        return $year->minus(Soles::percent($year, $discountPct));
    }
}
