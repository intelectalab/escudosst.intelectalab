<?php

namespace App\Core\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * Dinero en soles con objetos Money de brick/money (docs/02 §9): nunca float en los cálculos.
 *
 * - Entra desde la base (numeric(14,2), llega como texto), un formulario o un número y se redondea a céntimos (mitad
 *   hacia arriba, como el comprobante).
 * - Sale como texto «123.45» para la base (str) y como número solo para mostrar en JSON (num).
 * - Las partes (descuentos, IGV, prorrateos) se calculan con decimales exactos y cuadran al céntimo con el total.
 */
final class Soles
{
    public const CURRENCY = 'PEN';

    public const IGV_RATE = '0.18';

    public static function of(int|float|string|BigDecimal|Money|null $value): Money
    {
        if ($value instanceof Money) {
            return $value;
        }
        if ($value === null || $value === '') {
            return self::zero();
        }
        if (is_float($value)) {
            // La representación decimal corta del float (0.1 → «0.1»), no su valor binario exacto.
            $value = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }

        return Money::of($value, self::CURRENCY, null, RoundingMode::HALF_UP);
    }

    public static function zero(): Money
    {
        return Money::zero(self::CURRENCY);
    }

    public static function fromCents(int $cents): Money
    {
        return Money::ofMinor($cents, self::CURRENCY);
    }

    public static function cents(Money $m): int
    {
        return $m->getMinorAmount()->toInt();
    }

    /** Para guardar en la base (numeric) o enviar a un proveedor: «123.45». */
    public static function str(Money $m): string
    {
        return (string) $m->getAmount();
    }

    /** Solo para mostrar en una respuesta JSON; los cálculos se hacen con Money. */
    public static function num(Money $m): float
    {
        return $m->getAmount()->toFloat();
    }

    /** «S/ 1,234.50» (docs/02 §9). */
    public static function format(Money $m): string
    {
        $a = $m->getAmount();

        return ($a->isNegative() ? '− ' : '').'S/ '.number_format(abs($a->toFloat()), 2, '.', ',');
    }

    /** $m × $pct / 100, redondeado a céntimos. */
    public static function percent(Money $m, int|float|string $pct): Money
    {
        return $m->multipliedBy(BigDecimal::of(self::dec($pct))->dividedBy(100, 10, RoundingMode::HALF_UP), RoundingMode::HALF_UP);
    }

    /** Valor de venta de un precio con IGV incluido (total / 1.18); el IGV es la diferencia y cuadra con el total. */
    public static function withoutIgv(Money $total): Money
    {
        return $total->dividedBy(BigDecimal::one()->plus(self::IGV_RATE), RoundingMode::HALF_UP);
    }

    /** $part de $whole aplicado a $amount (p. ej. la parte gravada de una nota de crédito). */
    public static function proportion(Money $amount, Money $part, Money $whole): Money
    {
        if ($whole->isZero()) {
            return $amount;
        }

        return $amount->multipliedBy($part->getAmount()->dividedBy($whole->getAmount(), 12, RoundingMode::HALF_UP), RoundingMode::HALF_UP);
    }

    /**
     * Reparte $total según los pesos, sin perder ni sobrar un céntimo (el último se lleva la diferencia).
     *
     * @param  array<array-key, Money>  $weights
     * @return array<array-key, Money>
     */
    public static function allocate(Money $total, array $weights): array
    {
        $sum = array_reduce($weights, fn (Money $c, Money $w) => $c->plus($w), self::zero());
        $out = [];
        $left = $total;
        $keys = array_keys($weights);
        $last = end($keys);
        foreach ($weights as $k => $w) {
            $out[$k] = $k === $last ? $left : ($sum->isZero() ? self::zero() : self::proportion($total, $w, $sum));
            $left = $left->minus($out[$k]);
        }

        return $out;
    }

    public static function min(Money $a, Money $b): Money
    {
        return $a->isLessThan($b) ? $a : $b;
    }

    public static function max(Money $a, Money $b): Money
    {
        return $a->isGreaterThan($b) ? $a : $b;
    }

    private static function dec(int|float|string $n): string
    {
        return is_float($n) ? rtrim(rtrim(sprintf('%.6F', $n), '0'), '.') : (string) $n;
    }
}
