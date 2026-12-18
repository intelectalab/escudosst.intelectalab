<?php

namespace App\Modules\SUS\Support;

use App\Core\Support\Soles;

/**
 * Periodos de cobro de un plan (SCR-SUS-01 «Precio y suscripción»). Un periodo se identifica por sus meses:
 *  - 1 = mensual y 12 = anual (plans.billing_periods);
 *  - N (2 a 24, sin 1 ni 12) = otro periodo de plans.extra_periods, con su precio o, si está vacío, el mensual × N.
 * En subscriptions se guarda billing_period ('monthly', 'annual' o 'months') y period_months.
 */
final class BillingPeriods
{
    public const MIN_MONTHS = 2;

    public const MAX_MONTHS = 24;

    /** 'monthly' | 'annual' | 'months' según los meses. */
    public static function periodFor(int $months): string
    {
        return $months === 1 ? 'monthly' : ($months === 12 ? 'annual' : 'months');
    }

    /** Meses de un periodo guardado (lo antiguo sin period_months: mensual 1, anual 12). */
    public static function monthsFor(?string $period, ?int $months = null): int
    {
        return match ($period) {
            'annual' => 12,
            'months' => max(self::MIN_MONTHS, (int) $months),
            default => 1,
        };
    }

    public static function label(int $months): string
    {
        return match ($months) {
            1 => 'Mensual',
            12 => 'Anual',
            3 => 'Trimestral (cada 3 meses)',
            6 => 'Semestral (cada 6 meses)',
            default => "Cada {$months} meses",
        };
    }

    /** «1 mes», «3 meses», «2 años», «2 periodos de 3 meses». */
    public static function coverText(int $months, int $periods): string
    {
        return match ($months) {
            1 => $periods === 1 ? '1 mes' : "{$periods} meses",
            12 => $periods === 1 ? '1 año' : "{$periods} años",
            default => $periods === 1 ? "{$months} meses" : "{$periods} periodos de {$months} meses",
        };
    }

    /** @return list<array{months: int, price: ?float}> Otros periodos del plan, ordenados por meses. */
    public static function extras(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : $json;
        $out = [];
        foreach (is_array($list) ? $list : [] as $p) {
            $m = (int) ($p['months'] ?? 0);
            if ($m >= self::MIN_MONTHS && $m <= self::MAX_MONTHS && $m !== 12) {
                $out[$m] = ['months' => $m, 'price' => isset($p['price']) && $p['price'] !== '' && $p['price'] !== null ? Soles::num(Soles::of(is_numeric($p['price']) ? $p['price'] : (string) $p['price'])) : null];
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** @return list<int> Meses de cada periodo que ofrece el plan: mensual, anual y los otros. */
    public static function offered(array $billingPeriods, mixed $extraPeriods): array
    {
        $months = [];
        if (in_array('monthly', $billingPeriods, true)) {
            $months[] = 1;
        }
        foreach (self::extras($extraPeriods) as $p) {
            $months[] = $p['months'];
        }
        if (in_array('annual', $billingPeriods, true)) {
            $months[] = 12;
        }
        sort($months);

        return $months;
    }

    /**
     * Monto de UN periodo. Mensual: el precio mensual; anual: 12 × mensual − descuento anual; otro periodo: su precio
     * propio o el mensual × meses. Los complementos (precio mensual) se suman por la cantidad de meses (anual con descuento).
     * Null si el precio del plan aún está «por definir».
     */
    public static function price(float|string|null $planMonthly, float|string $addonsMonthly, int $months, mixed $extraPeriods, float|string $annualDiscountPct): ?float
    {
        if ($planMonthly === null || $planMonthly === '') {
            return null;
        }
        $plan = Soles::of($planMonthly);
        $addons = Soles::of($addonsMonthly);
        if ($months === 1 || $months === 12) {
            return Pricing::forPeriod(Soles::str($plan->plus($addons)), $months === 12 ? 'annual' : 'monthly', $annualDiscountPct);
        }
        $own = null;
        foreach (self::extras($extraPeriods) as $p) {
            if ($p['months'] === $months && $p['price'] !== null) {
                $own = Soles::of($p['price']);
            }
        }

        return Soles::num(($own ?? $plan->multipliedBy($months))->plus($addons->multipliedBy($months)));
    }

    /** @return list<array{months: int, label: string, price: ?float}> */
    public static function options(array $billingPeriods, mixed $extraPeriods, float|string|null $planMonthly, float|string $addonsMonthly, float|string $annualDiscountPct, bool $priced = true): array
    {
        return array_map(fn (int $m) => [
            'months' => $m,
            'label' => self::label($m),
            'price' => $priced ? self::price($planMonthly, $addonsMonthly, $m, $extraPeriods, $annualDiscountPct) : null,
        ], self::offered($billingPeriods, $extraPeriods));
    }
}
