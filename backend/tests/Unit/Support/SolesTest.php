<?php

use App\Core\Support\Soles;
use App\Modules\SUS\Support\BillingPeriods;
use App\Modules\SUS\Support\Pricing;

/*
 * docs/02 §9: el dinero se calcula con decimales exactos (brick/money), nunca con float.
 */

it('suma sin errores de coma flotante y redondea a céntimos', function () {
    expect(Soles::str(Soles::of('0.10')->plus(Soles::of('0.20'))))->toBe('0.30')
        ->and(Soles::str(Soles::of(0.1)->plus(Soles::of(0.2))))->toBe('0.30')
        ->and(Soles::str(Soles::of('10.005')))->toBe('10.01')
        ->and(Soles::cents(Soles::of('118.00')))->toBe(11800)
        ->and(Soles::str(Soles::fromCents(5099)))->toBe('50.99')
        ->and(Soles::num(Soles::of('118.50')))->toBe(118.5)
        ->and(Soles::format(Soles::of('1234.5')))->toBe('S/ 1,234.50');
});

it('separa el IGV del total y calcula el porcentaje al céntimo', function () {
    $base = Soles::withoutIgv(Soles::of('118.00'));
    expect(Soles::str($base))->toBe('100.00')
        ->and(Soles::str(Soles::percent(Soles::of('199.90'), '15')))->toBe('29.99')
        ->and(Soles::str(Soles::proportion(Soles::of('50.00'), Soles::of('100.00'), Soles::of('118.00'))))->toBe('42.37');
});

it('reparte un monto sin perder ni sumar céntimos', function () {
    $parts = Soles::allocate(Soles::of('100.00'), [Soles::of('1'), Soles::of('1'), Soles::of('1')]);
    expect(array_map(fn ($m) => Soles::str($m), $parts))->toBe(['33.33', '33.33', '33.34'])
        ->and(Soles::str(array_reduce($parts, fn ($c, $m) => $c->plus($m), Soles::zero())))->toBe('100.00');
});

it('calcula el precio de cada periodo del plan con decimales exactos', function () {
    expect(Pricing::forPeriod('99.90', 'monthly', 0))->toBe(99.9)
        ->and(Pricing::forPeriod('99.90', 'annual', '10'))->toBe(1078.92)
        ->and(Pricing::forPeriod(null, 'annual', 0))->toBeNull()
        ->and(BillingPeriods::price('0.10', '0.20', 3, null, 0))->toBe(0.9)
        ->and(BillingPeriods::price('50', '10', 6, [['months' => 6, 'price' => '250.50']], 0))->toBe(310.5);
});
