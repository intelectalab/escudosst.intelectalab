<?php

// Pendientes de código, grupo 6 (seguridad): espera creciente en el bloqueo y límite por IP (docs/10 §5), la clave
// médica deja de valer al cerrar sesión (08 §2), inactividad más corta para roles médicos (10 §5), base médica caída
// responde «Temporalmente no disponible» (09 §4) y captcha en la activación del trabajador y en la compra de cursos (08 §10).

use App\Core\Tenancy\DbContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

function g6Doctor(): string
{
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $role = DB::selectOne("select id from roles where account_id is null and code = 'occupational_doctor'")->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    DB::select("select set_config('app.company_id', '', false)");

    return $uid;
}

it('cada bloqueo nuevo sin un ingreso correcto entre medio dura el doble', function () {
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/login', ['email' => ESENCIAL_EMAIL, 'password' => 'mala'])->assertStatus(401);
    }
    $id = DB::connection('platform')->selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DbContext::setUser($id);
    $mins = fn () => (int) round((strtotime(DB::selectOne('select locked_until from users where id = ?', [$id])->locked_until) - time()) / 60);
    expect($mins())->toBe(15);

    DB::update("update users set locked_until = now() - interval '1 minute' where id = ?", [$id]);
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/login', ['email' => ESENCIAL_EMAIL, 'password' => 'mala'])->assertStatus(401);
    }
    DbContext::setUser($id);
    expect($mins())->toBe(30)->and(DB::selectOne('select status from users where id = ?', [$id])->status)->toBe('locked');
});

it('limita los intentos de ingreso desde una misma IP aunque cambie el correo', function () {
    config(['escudo.auth.login_per_ip_minute' => 3]);
    foreach (['a1@x.test', 'a2@x.test', 'a3@x.test'] as $e) {
        $this->postJson('/api/v1/auth/login', ['email' => $e, 'password' => 'mala'])->assertStatus(401);
    }
    $this->postJson('/api/v1/auth/login', ['email' => 'a4@x.test', 'password' => 'mala'])->assertStatus(429);
});

it('al cerrar sesión deja de valer la clave médica abierta', function () {
    $uid = g6Doctor();
    $token = loginAs(ESENCIAL_EMAIL);
    $r = medReauth('/api/v1/emo/reauth', authHeaders($token, HUAYLAS_ID), ESENCIAL_EMAIL)->assertOk()->json('data.reauth_id');
    expect(Cache::has("vmd-reauth:{$r}"))->toBeTrue();

    $this->postJson('/api/v1/auth/logout', [], authHeaders($token))->assertNoContent();
    expect(Cache::has("vmd-reauth:{$r}"))->toBeFalse();
    DbContext::setUser($uid);
    expect(DB::selectOne('select revoked_at from sessions_mfa where id = ?', [$r])->revoked_at)->not->toBeNull();
});

it('el médico ocupacional se cierra antes por inactividad que el resto', function () {
    $doctor = loginAs(ESENCIAL_EMAIL);
    $other = loginAs(CORPORATIVO_EMAIL);
    // Antes de tener el rol médico, 20 minutos sin usar la sesión no la cierran.
    DB::update("update personal_access_tokens set last_used_at = now() - interval '20 minutes' where id = ?", [explode('|', $doctor)[0]]);
    $this->getJson('/api/v1/me', authHeaders($doctor))->assertOk();

    $uid = g6Doctor();
    Cache::forget("idle-policy:{$uid}");
    DB::update("update personal_access_tokens set last_used_at = now() - interval '20 minutes' where id in (?, ?)", [explode('|', $doctor)[0], explode('|', $other)[0]]);
    $this->getJson('/api/v1/me', authHeaders($doctor))->assertStatus(401);
    $this->getJson('/api/v1/me', authHeaders($other))->assertOk();
});

it('si la base médica no responde, dice «Temporalmente no disponible»', function () {
    Route::middleware('api')->get('api/v1/_g6/medica', fn () => DB::connection('medical')->select('select 1'));
    config(['database.connections.medical.host' => '127.0.0.1', 'database.connections.medical.port' => 1, 'app.debug' => false]);
    DB::purge('medical');
    $this->getJson('/api/v1/_g6/medica')->assertStatus(503)->assertJsonPath('type', 'medical_unavailable')
        ->assertJsonPath('title', 'Temporalmente no disponible');
    DB::purge('medical');
});

it('con captcha configurado, la activación del trabajador y la compra de cursos lo exigen', function () {
    config(['escudo.form_shield.turnstile_secret' => 'secreto-de-prueba']);
    Http::fake(['challenges.cloudflare.com/*' => fn ($req) => Http::response(['success' => ($req->data()['response'] ?? '') === 'bueno'])]);

    $this->postJson('/api/v1/auth/worker/activate', ['dni' => '12345678', 'code' => 'ABCDEF', 'pin' => '135790', 'pin_confirmation' => '135790'])
        ->assertStatus(403)->assertJsonPath('type', 'captcha_failed');
    $this->postJson('/api/v1/public/courses/catalogo-demo/cart', ['items' => []])->assertStatus(403)->assertJsonPath('type', 'captcha_failed');
    $this->postJson('/api/v1/public/courses/catalogo-demo/curso-demo/order', [])->assertStatus(403)->assertJsonPath('type', 'captcha_failed');
    $this->postJson('/api/v1/public/courses/catalogo-demo/orders/PED-2026-00001/pay', ['cf_token' => 'malo'])->assertStatus(403);

    // Con un captcha válido pasa a la validación normal.
    $this->postJson('/api/v1/auth/worker/activate', ['cf_token' => 'bueno'])->assertStatus(422);
});

it('cada empresa ajusta los minutos sin uso; con varias empresas rige el más corto', function () {
    $token = loginAs(CORPORATIVO_EMAIL);
    $id = explode('|', $token)[0];
    $uid = DB::selectOne('select tokenable_id from personal_access_tokens where id = ?', [$id])->tokenable_id;
    $this->putJson('/api/v1/company-settings/idle_minutes', ['value' => 3], authHeaders($token, HUAYLAS_ID))->assertStatus(422);
    $this->putJson('/api/v1/company-settings/idle_minutes', ['value' => 10], authHeaders($token, HUAYLAS_ID))->assertOk();
    Cache::forget("idle-policy:{$uid}");

    DB::update("update personal_access_tokens set last_used_at = now() - interval '8 minutes' where id = ?", [$id]);
    $this->getJson('/api/v1/me', authHeaders($token))->assertOk();
    DB::update("update personal_access_tokens set last_used_at = now() - interval '12 minutes' where id = ?", [$id]);
    $this->getJson('/api/v1/me', authHeaders($token))->assertStatus(401);
});
