<?php

// Historias pendientes de Proyectos, grupo 3 (panel y sitio): WEB-22 (responsable y exportación de leads; Soporte ve solo lo suyo),
// WEB-21 (responsable de la solicitud y conversión en cuenta de prueba), WEB-48 (Soporte mantiene su propio horario),
// WEB-14 (historial de aceptaciones) y SUS-04 (comprobantes en «Mi suscripción»).

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    app('auth')->forgetGuards();
    // Lo que se escribe por la conexión de la plataforma se revierte al terminar (como en DemoBookingTest).
    DB::connection('platform')->beginTransaction();
    $this->owner = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    $this->h = authHeaders(tokenFor(ADMIN_EMAIL));
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function g3AsSupport(string $owner): array
{
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$owner]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$owner]);
    app('auth')->forgetGuards();
    $GLOBALS['sus_tokens'] = [];

    return authHeaders(tokenFor(ADMIN_EMAIL));
}

it('el Dueño asigna leads y exporta todos con la columna de consentimiento (WEB-22)', function () {
    $db = DB::connection('platform');
    $a = $db->table('marketing_leads')->insertGetId(['email' => 'g3a-'.uniqid().'@ejemplo.pe', 'source' => 'demo', 'marketing_consent' => true, 'marketing_consent_at' => now()]);
    $b = $db->table('marketing_leads')->insertGetId(['email' => 'g3b-'.uniqid().'@ejemplo.pe', 'source' => 'contact', 'marketing_consent' => false]);
    $this->postJson('/api/v1/internal/site/leads/assign', ['ids' => [$a], 'user_id' => $this->owner], $this->h)->assertOk()->assertJsonPath('data.updated', 1);
    $rows = collect($this->getJson('/api/v1/internal/site/leads', $this->h)->assertOk()->json('data'))->keyBy('id');
    expect($rows[$a]['assigned_to'])->toBe($this->owner)->and($rows[$b]['assigned_to'])->toBeNull();

    $csv = $this->get('/api/v1/internal/site/leads/export', $this->h)->assertOk()->streamedContent();
    expect($csv)->toContain('Consentimiento comercial')->toContain('Responsable');
    $emails = $db->select('select email from marketing_leads where id in (?, ?)', [$a, $b]);
    foreach ($emails as $e) {
        expect($csv)->toContain($e->email);   // todos, no solo quienes aceptaron
    }
    $only = $this->get('/api/v1/internal/site/leads/export?consent=1', $this->h)->assertOk()->streamedContent();
    expect($only)->not->toContain(collect($emails)->first(fn ($e) => str_starts_with($e->email, 'g3b-'))->email);
});

it('Soporte ve solo los leads y las solicitudes que tiene asignados y no asigna (RN-WEB-33)', function () {
    $db = DB::connection('platform');
    $mine = $db->table('marketing_leads')->insertGetId(['email' => 'g3m-'.uniqid().'@ejemplo.pe', 'source' => 'demo', 'assigned_to' => $this->owner]);
    $other = $db->table('marketing_leads')->insertGetId(['email' => 'g3o-'.uniqid().'@ejemplo.pe', 'source' => 'demo']);
    $h = g3AsSupport($this->owner);
    $ids = array_column($this->getJson('/api/v1/internal/site/leads', $h)->assertOk()->json('data'), 'id');
    expect($ids)->toContain($mine)->not->toContain($other);
    $this->getJson("/api/v1/internal/site/leads/{$other}", $h)->assertNotFound();
    $this->postJson('/api/v1/internal/site/leads/assign', ['ids' => [$other], 'user_id' => $this->owner], $h)->assertForbidden();
    $this->get('/api/v1/internal/site/leads/export', $h)->assertForbidden();
});

it('la solicitud se asigna y se convierte en cuenta de prueba Profesional (WEB-21)', function () {
    // El alta de la cuenta usa dos conexiones: aquí se trabaja sin transacción (como en AccountsTest) y se limpia al final.
    DB::connection('platform')->rollBack(0);
    $db = DB::connection('platform');
    $email = 'g3c-'.uniqid().'@ejemplo.pe';
    $req = $db->table('demo_requests')->insertGetId(['request_type' => 'demo', 'full_name' => 'Rosa Prueba', 'company_name' => 'Prueba G3 SAC', 'email' => $email, 'privacy_consent' => true, 'headcount' => 30]);
    $db->table('marketing_leads')->insert(['email' => $email, 'source' => 'demo']);
    $this->postJson("/api/v1/internal/site/requests/{$req}/assign", ['user_id' => $this->owner], $this->h)->assertOk();
    expect($db->selectOne('select assigned_to from marketing_leads where email = ?', [$email])->assigned_to)->toBe($this->owner);

    $this->postJson("/api/v1/internal/site/requests/{$req}/convert", ['ruc' => '123', 'legal_name' => 'Prueba G3 SAC', 'headcount' => 30, 'admin_name' => 'Rosa Prueba', 'admin_email' => $email], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('ruc');
    // RUC con su dígito verificador (mismo cálculo que App\Core\Support\Ruc).
    $base = '20'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) {
        $sum += (int) $base[$i] * $w;
    }
    $dv = 11 - ($sum % 11);
    $ruc = $base.($dv === 10 ? 0 : ($dv === 11 ? 1 : $dv));
    $acc = $this->postJson("/api/v1/internal/site/requests/{$req}/convert", ['ruc' => $ruc, 'legal_name' => 'Prueba G3 SAC', 'headcount' => 30, 'admin_name' => 'Rosa Prueba', 'admin_email' => $email], $this->h)
        ->assertCreated()->json('data.account_id');
    $row = $db->selectOne('select status, converted_account_id from demo_requests where id = ?', [$req]);
    expect($row->status)->toBe('converted')->and($row->converted_account_id)->toBe($acc);
    $sub = $db->selectOne('select s.status, p.code from subscriptions s join plans p on p.id = s.plan_id where s.account_id = ?', [$acc]);
    expect($sub->status)->toBe('trialing')->and($sub->code)->toBe('P');
    expect($db->selectOne('select status, account_id from marketing_leads where email = ?', [$email])->account_id)->toBe($acc);
    $this->postJson("/api/v1/internal/site/requests/{$req}/convert", ['ruc' => $ruc, 'legal_name' => 'Prueba G3 SAC', 'headcount' => 30, 'admin_name' => 'Rosa Prueba', 'admin_email' => $email], $this->h)->assertStatus(409);
    $db->update('update demo_requests set deleted_at = now() where id = ?', [$req]);
    $db->update('update marketing_leads set deleted_at = now() where email = ?', [$email]);
});

it('Soporte cambia su propio horario y agrega bloqueos a su agenda, no a la de otros (WEB-48)', function () {
    $db = DB::connection('platform');
    $host = $db->table('demo_hosts')->insertGetId(['user_id' => $this->owner, 'display_name' => 'Anfitrión G3', 'email' => 'g3host@ejemplo.pe', 'timezone' => 'America/Lima', 'calendar_provider' => 'none', 'is_active' => true]);
    $h = g3AsSupport($this->owner);
    $this->putJson('/api/v1/internal/site/demos/my-availability', ['rules' => [['weekday' => 2, 'start_time' => '10:00', 'end_time' => '09:00']]], $h)->assertStatus(422);
    $this->putJson('/api/v1/internal/site/demos/my-availability', ['rules' => [['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']]], $h)->assertOk()->assertJsonPath('data.id', $host);
    expect((int) $db->selectOne('select count(*) as n from demo_availability_rules where host_id = ?', [$host])->n)->toBe(1);
    $b = $this->postJson('/api/v1/internal/site/demos/my-blackouts', ['starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDays(2)->toIso8601String(), 'reason' => 'Vacaciones'], $h)
        ->assertCreated()->json('data.id');
    expect($db->selectOne('select host_id from demo_blackouts where id = ?', [$b])->host_id)->toBe($host);
    $this->postJson('/api/v1/internal/site/demos/blackouts', ['starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDays(2)->toIso8601String()], $h)->assertForbidden();
    expect($this->getJson('/api/v1/internal/site/demos', $h)->assertOk()->json('data.my_host_id'))->toBe($host);
});

it('el administrador ve su historial de aceptaciones y sus comprobantes (WEB-14, SUS-04)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $r = $this->getJson('/api/v1/me/legal-acceptances', $h)->assertOk()->json();
    expect($r)->toHaveKey('data')->toHaveKey('account_admin');
    $d = $this->getJson('/api/v1/me/subscription/detail', $h)->assertOk()->json('data');
    expect($d)->toHaveKey('invoices')->and($d['invoices'])->toBeArray();
});
