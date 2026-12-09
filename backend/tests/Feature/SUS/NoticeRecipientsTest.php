<?php

// Avisos de suscripción con varios responsables: la clave única de avisos es por empresa, así que cada destinatario
// lleva la suya. Antes, el segundo chocaba con el índice y cortaba la tarea de renovación.

use App\Modules\SUS\Mail\SubscriptionNoticeMail;
use App\Modules\SUS\Services\SubscriptionNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    DB::connection('pgsql')->beginTransaction();
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

it('avisa a cada responsable de la empresa una sola vez aunque sean varios', function () {
    Mail::fake();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $role = DB::selectOne("select id from roles where account_id is null and code = 'sst_manager'")->id;
    foreach ([PROFESIONAL_EMAIL, ESENCIAL_EMAIL] as $email) {
        $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
        DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    }
    $sub = DB::connection('platform')->selectOne(
        'select s.id, s.company_id, c.legal_name as company_name, p.name as plan_name, null as billing_email
           from subscriptions s join companies c on c.id = s.company_id join plans p on p.id = s.plan_id where s.company_id = ?', [HUAYLAS_ID]);
    $notifier = app(SubscriptionNotifier::class);
    $data = ['end' => now()->addDays(3)->toDateString(), 'days' => 3];

    $n = $notifier->notify($sub, 'reminder', $data, 'reminder:prueba-varios');
    expect($n)->toBeGreaterThanOrEqual(2);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $count = fn () => (int) DB::selectOne("select count(*) n from notifications where company_id = ? and dedupe_key like 'reminder:prueba-varios:%'", [HUAYLAS_ID])->n;
    expect($count())->toBe($n);
    Mail::assertSent(SubscriptionNoticeMail::class);

    // Repetir el mismo aviso no duplica los de la app.
    $notifier->notify($sub, 'reminder', $data, 'reminder:prueba-varios');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect($count())->toBe($n);
});
