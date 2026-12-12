<?php

// SCR-SUS-01 «Precio y suscripción»: otros periodos de pago (cada N meses, con precio propio o mensual × meses)
// y periodo predeterminado del plan; la empresa nueva nace con él y el registro de pago lo propone y permite cambiarlo.
//
// La conexión 'platform' no entra en la transacción de la prueba: se guardan planes y suscripciones antes de cada
// prueba y se restauran después; lo creado en la prueba se da de baja lógica.

use App\Modules\SUS\Support\BillingPeriods;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

function periodsApi(string $method, string $uri, array $data = [])
{
    return test()->json($method, '/api/v1/internal/'.$uri, $data, authHeaders(tokenFor(ADMIN_EMAIL)));
}

function periodsRuc(): string
{
    $base = '20'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) {
        $sum += (int) $base[$i] * $w;
    }
    $check = 11 - ($sum % 11);

    return $base.($check === 10 ? 0 : ($check === 11 ? 1 : $check));
}

/** Cuerpo completo del PATCH de un plan, con los datos que tiene hoy. */
function planBody(string $code, array $overrides = []): array
{
    $p = collect(periodsApi('GET', 'plans')->json('plans'))->firstWhere('code', $code);

    return $overrides + [
        'name' => $p['name'], 'description' => $p['description'], 'price_reference' => $p['price_reference'],
        'billing_periods' => $p['billing_periods'], 'extra_periods' => $p['extra_periods'], 'default_period_months' => $p['default_period_months'],
        'is_public' => $p['is_public'], 'is_active' => $p['is_active'], 'limits' => $p['limits'],
    ];
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->started = $db->selectOne("select now() - interval '1 second' as t")->t;
    $this->snapshotPlans = $db->select('select * from plans');
    $this->snapshotSubs = $db->select('select id, plan_id, status, billing_period, period_months, cancel_reason, grace_until, current_period_start, current_period_end from subscriptions');
    $this->snapshotFlags = $db->select('select id, mode, source from feature_flags');
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    $db->transaction(function () use ($db) {
        foreach ($this->snapshotPlans as $p) {
            $row = (array) $p;
            unset($row['id'], $row['created_at'], $row['updated_at']);
            $db->table('plans')->where('id', $p->id)->update($row);
        }
        foreach ($this->snapshotSubs as $s) {
            $db->update(
                'update subscriptions set plan_id = ?, status = ?, billing_period = ?, period_months = ?, cancel_reason = ?, grace_until = ?,
                        current_period_start = ?, current_period_end = ? where id = ?',
                [$s->plan_id, $s->status, $s->billing_period, $s->period_months, $s->cancel_reason, $s->grace_until, $s->current_period_start, $s->current_period_end, $s->id]
            );
        }
        foreach ($this->snapshotFlags as $f) {
            $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
        }
        $db->update('update payments set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
        $db->update('update invoices set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
        $db->update('update subscriptions set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
        $db->update('update companies set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
        $db->update('update accounts set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
        $db->update("update users set deleted_at = now() where created_at >= ? and email like '%@periodos.test' and deleted_at is null", [$this->started]);
    });
});

it('guarda otros periodos de pago con precio propio o vacío y el periodo predeterminado, y lo registra en la bitácora', function () {
    periodsApi('PATCH', 'plans/P', planBody('P', [
        'price_reference' => 100,
        'billing_periods' => ['monthly', 'annual'],
        'extra_periods' => [['months' => 6, 'price' => 540], ['months' => 3, 'price' => null], ['months' => 4, 'price' => '']],
        'default_period_months' => 3,
    ]))->assertNoContent();

    $p = collect(periodsApi('GET', 'plans')->json('plans'))->firstWhere('code', 'P');
    expect($p['extra_periods'])->toEqual([['months' => 3, 'price' => null], ['months' => 4, 'price' => null], ['months' => 6, 'price' => 540.0]])
        ->and($p['default_period_months'])->toBe(3);

    $log = DB::connection('platform')->selectOne("select changes from audit_logs where entity_type = 'plans' and action = 'plan_updated' order by occurred_at desc limit 1");
    expect(json_decode($log->changes, true))->toHaveKeys(['extra_periods', 'default_period_months']);

    // Guardar lo mismo otra vez no cuenta como cambio de los periodos (no deja otra entrada con ellos).
    $count = fn () => (int) DB::connection('platform')->selectOne("select count(*) as n from audit_logs where entity_type = 'plans' and action = 'plan_updated' and jsonb_exists(changes::jsonb, 'extra_periods')")->n;
    $before = $count();
    periodsApi('PATCH', 'plans/P', planBody('P'))->assertNoContent();
    expect($count())->toBe($before);
});

it('valida los periodos: de 2 a 24 meses, sin el anual ni repetidos, precio no negativo y predeterminado ofrecido', function () {
    $res = periodsApi('PATCH', 'plans/E', planBody('E', [
        'extra_periods' => [['months' => 1], ['months' => 12], ['months' => 25], ['months' => 3, 'price' => -1], ['months' => 3]],
    ]))->assertStatus(422);
    $e = $res->json('errors');
    expect($e['extra_periods.0.months'][0])->toBe('Un periodo dura al menos 2 meses (1 mes es el pago mensual).')
        ->and($e['extra_periods.1.months'][0])->toBe('Cada 12 meses es el pago anual: márcalo en «Formas de pago».')
        ->and($e['extra_periods.2.months'][0])->toBe('Un periodo puede durar hasta 24 meses.')
        ->and($e['extra_periods.3.price'][0])->toBe('El precio no puede ser negativo.')
        ->and($e['extra_periods.4.months'][0])->toBe('Ese periodo ya está en la lista.');

    periodsApi('PATCH', 'plans/E', planBody('E', ['billing_periods' => ['monthly'], 'extra_periods' => [['months' => 3]], 'default_period_months' => 12]))
        ->assertStatus(422)->assertJsonPath('errors.default_period_months.0', 'El periodo predeterminado debe ser uno de los que ofrece el plan.');
});

it('la empresa nueva nace pagando por el periodo predeterminado del plan; un periodo que el plan no ofrece se rechaza', function () {
    Mail::fake();
    periodsApi('PATCH', 'plans/C', planBody('C', ['billing_periods' => ['monthly', 'annual'], 'extra_periods' => [['months' => 6, 'price' => null]], 'default_period_months' => 6]))->assertNoContent();
    $payload = fn () => [
        'account_type' => 'direct', 'ruc' => periodsRuc(), 'legal_name' => 'Constructora Periodos S.A.C.', 'headcount' => 30,
        'start' => 'active', 'plan' => 'C', 'admin_name' => 'Ana Periodos', 'admin_email' => 'ana.'.bin2hex(random_bytes(4)).'@periodos.test',
    ];

    $company = periodsApi('POST', 'accounts', $payload())->assertCreated()->json('data.company_id');
    $s = DB::connection('platform')->selectOne(
        "select billing_period, period_months, current_period_end::date = (current_period_start + interval '6 months')::date as six from subscriptions where company_id = ?", [$company]);
    expect($s->billing_period)->toBe('months')->and($s->period_months)->toBe(6)->and($s->six)->toBeTrue();

    $annual = periodsApi('POST', 'accounts', $payload() + ['period_months' => 12])->assertCreated()->json('data.company_id');
    expect(DB::connection('platform')->selectOne('select billing_period, period_months from subscriptions where company_id = ?', [$annual]))
        ->billing_period->toBe('annual');

    periodsApi('POST', 'accounts', $payload() + ['period_months' => 3])
        ->assertStatus(422)->assertJsonPath('errors.period_months.0', 'El plan elegido no se cobra con ese periodo.');
});

it('el registro de pago propone los periodos del plan con su monto y, al elegir otro, la suscripción pasa a él', function () {
    Mail::fake();
    periodsApi('PATCH', 'plans/E', planBody('E', ['price_reference' => 100, 'billing_periods' => ['monthly'], 'extra_periods' => [['months' => 3, 'price' => 270], ['months' => 6, 'price' => null]], 'default_period_months' => 1]))->assertNoContent();
    $db = DB::connection('platform');
    $sub = $db->selectOne('select s.id from subscriptions s where s.company_id = ? and s.deleted_at is null order by s.started_at desc limit 1', [AGRO_ID]);
    $db->update("update subscriptions set status = 'active', billing_period = 'monthly', period_months = 1, current_period_end = now() + interval '5 days' where id = ?", [$sub->id]);

    $agro = collect(periodsApi('GET', 'accounts/01900000-0000-7000-8000-000000000001')->json('data.companies'))->firstWhere('id', AGRO_ID);
    $options = collect($agro['subscription']['period_options'])->keyBy('months');
    expect($agro['subscription']['period_months'])->toBe(1)
        ->and($agro['subscription']['period_label'])->toBe('Mensual')
        ->and($options->keys()->all())->toBe([1, 3, 6])
        ->and($options[3]['label'])->toBe('Trimestral (cada 3 meses)');
    if ($agro['subscription']['period_price'] !== null) {   // con complementos con precio, se suman por los meses
        $addons = $agro['subscription']['period_price'] - 100;
        expect($options[3]['price'])->toEqual(round(270 + $addons * 3, 2))
            ->and($options[6]['price'])->toEqual(round(600 + $addons * 6, 2));
    }

    periodsApi('POST', "subscriptions/{$sub->id}/payments", ['amount' => 270, 'method' => 'transfer', 'paid_at' => now()->toDateString(), 'periods' => 1, 'period_months' => 12])
        ->assertStatus(422)->assertJsonPath('errors.period_months.0', 'El plan de esta empresa no se cobra con ese periodo.');

    $before = $db->selectOne('select current_period_end from subscriptions where id = ?', [$sub->id])->current_period_end;
    periodsApi('POST', "subscriptions/{$sub->id}/payments", ['amount' => 540, 'method' => 'transfer', 'paid_at' => now()->toDateString(), 'periods' => 2, 'period_months' => 3])
        ->assertCreated();

    $s = $db->selectOne("select billing_period, period_months, current_period_end = (?::timestamptz + interval '6 months') as ok from subscriptions where id = ?", [$before, $sub->id]);
    expect($s->billing_period)->toBe('months')->and($s->period_months)->toBe(3)->and($s->ok)->toBeTrue();
    $line = json_decode($db->selectOne('select lines from invoices where subscription_id = ? order by created_at desc limit 1', [$sub->id])->lines, true)[0];
    expect($line['description'])->toEndWith('2 periodos de 3 meses');

    // La empresa ve en «Mi suscripción» cómo paga.
    $this->getJson('/api/v1/me/subscription', authHeaders(tokenFor(ESENCIAL_EMAIL), AGRO_ID))
        ->assertOk()->assertJsonPath('data.period_label', 'Trimestral (cada 3 meses)');
});

it('calcula el monto de cada periodo: propio, mensual × meses o anual con descuento', function () {
    $extras = [['months' => 3, 'price' => 270], ['months' => 6, 'price' => null]];
    expect(BillingPeriods::price(100, 10, 1, $extras, 20))->toBe(110.0)
        ->and(BillingPeriods::price(100, 10, 3, $extras, 20))->toBe(300.0)
        ->and(BillingPeriods::price(100, 10, 6, $extras, 20))->toBe(660.0)
        ->and(BillingPeriods::price(100, 10, 12, $extras, 20))->toBe(1056.0)
        ->and(BillingPeriods::price(null, 10, 3, $extras, 20))->toBeNull()
        ->and(BillingPeriods::offered(['annual'], $extras))->toBe([3, 6, 12])
        ->and(BillingPeriods::coverText(12, 2))->toBe('2 años');
});
