<?php

// Mi cuenta (nombre, contraseña, correo con confirmación), «Olvidé mi contraseña» y equipo de la plataforma.

use App\Core\Contracts\MailChannel;
use App\Models\User;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Mail::fake();
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

/** Token del último correo con botón enviado a $email. */
function linkTokenFor(string $email): string
{
    $url = null;
    Mail::assertSent(SiteRequestMail::class, function ($m) use ($email, &$url) {
        if ($m->hasTo($email) && $m->buttonUrl) {
            $url = $m->buttonUrl;
        }

        return true;
    });

    return basename((string) $url);
}

/**
 * Fila del usuario como la ve la aplicación: los cambios de la propia persona van por la conexión «pgsql» (dentro de
 * la transacción de la prueba); si esa conexión aún no la ve (recién invitada), se lee con la de la plataforma.
 */
function userRow(string $email): ?object
{
    $id = DB::connection('platform')->selectOne('select id from users where lower(email) = ?', [strtolower($email)])?->id;

    return $id ? userById($id) : null;
}

function userById(string $id): ?object
{
    $db = DB::connection('pgsql');
    $db->select("select set_config('app.user_id', ?, true)", [$id]);

    return $db->selectOne('select * from users where id = ?', [$id])
        ?? DB::connection('platform')->selectOne('select * from users where id = ?', [$id]);
}

it('cambia el nombre y la contraseña (pide la actual)', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL));
    $this->patchJson('/api/v1/me/profile', ['full_name' => 'Nombre Nuevo'], $h)->assertNoContent();
    expect(userRow(ESENCIAL_EMAIL)->full_name)->toBe('Nombre Nuevo');

    $this->postJson('/api/v1/me/password', ['current_password' => 'mala', 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('current_password');
    $this->postJson('/api/v1/me/password', ['current_password' => DEMO_PASSWORD, 'password' => 'corta', 'password_confirmation' => 'corta'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('password');
    $this->postJson('/api/v1/me/password', ['current_password' => DEMO_PASSWORD, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'], $h)
        ->assertNoContent();
    expect(Hash::check('NuevaClave2026', userRow(ESENCIAL_EMAIL)->password_hash))->toBeTrue();
    // docs/10: Argon2id; 11 caracteres no alcanzan aunque mezclen letras y números.
    expect(userRow(ESENCIAL_EMAIL)->password_hash)->toStartWith('$argon2id$');
    $this->postJson('/api/v1/me/password', ['current_password' => 'NuevaClave2026', 'password' => 'Clave2026ab', 'password_confirmation' => 'Clave2026ab'], $h)
        ->assertStatus(422)->assertJsonPath('errors.password.0', 'Usa al menos 12 caracteres.');
});

it('una contraseña guardada con bcrypt sigue sirviendo y pasa a Argon2id al ingresar', function () {
    $u = userRow(ESENCIAL_EMAIL);
    expect($u->password_hash)->toStartWith('$2y$');
    loginAs(ESENCIAL_EMAIL);
    expect(userRow(ESENCIAL_EMAIL)->password_hash)->toStartWith('$argon2id$');
    app('auth')->forgetGuards();
    loginAs(ESENCIAL_EMAIL);   // y sigue ingresando
});

/** Código del último «Confirma tu correo nuevo» enviado a $email. */
function emailChangeCode(string $email): string
{
    $code = null;
    Mail::assertSent(SiteRequestMail::class, function ($m) use ($email, &$code) {
        if ($m->hasTo($email) && $m->title === 'Confirma tu correo nuevo') {
            $code = $m->rows[0][1];
        }

        return true;
    });

    return (string) $code;
}

/** Ingreso con contraseña: solo importa si la acepta (200) o no (401). */
function passwordLogin(string $email, string $password = DEMO_PASSWORD): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
}

it('el correo nuevo se confirma con el código que llega a ese correo (empresa y superadmin)', function (string $actual) {
    $h = authHeaders(tokenFor($actual));
    $id = userRow($actual)->id;
    $this->postJson('/api/v1/me/email', ['email' => 'nuevo@escudo.test', 'current_password' => 'mala'], $h)->assertStatus(422)->assertJsonValidationErrors('current_password');
    $this->postJson('/api/v1/me/email', ['email' => strtoupper(PROFESIONAL_EMAIL), 'current_password' => DEMO_PASSWORD], $h)->assertStatus(422)->assertJsonValidationErrors('email');
    $this->postJson('/api/v1/me/email/confirm', ['code' => '123456'], $h)->assertStatus(422);   // sin pedido no hay qué confirmar
    $this->postJson('/api/v1/me/email', ['email' => 'nuevo@escudo.test', 'current_password' => DEMO_PASSWORD], $h)->assertNoContent();
    expect(userById($id)->email)->toBe($actual);   // aún el anterior

    $code = emailChangeCode('nuevo@escudo.test');
    $this->postJson('/api/v1/me/email/confirm', ['code' => $code === '000000' ? '111111' : '000000'], $h)->assertStatus(422)->assertJsonPath('errors.code.0', 'El código no es correcto.');
    expect(userById($id)->email)->toBe($actual);
    $this->postJson('/api/v1/me/email/confirm', ['code' => $code], $h)->assertOk()->assertJsonPath('data.email', 'nuevo@escudo.test');
    expect(userById($id)->email)->toBe('nuevo@escudo.test');
    $this->postJson('/api/v1/me/email/confirm', ['code' => $code], $h)->assertStatus(422);   // un solo uso

    passwordLogin($actual)->assertStatus(401);
    passwordLogin('nuevo@escudo.test')->assertOk();
    $log = DB::connection('platform')->selectOne("select changes from audit_logs where action = 'email_changed' and entity_id = ? order by occurred_at desc limit 1", [$id]);
    expect(json_decode($log->changes, true))->toBe(['to' => 'nuevo@escudo.test', 'from' => $actual]);
})->with([ESENCIAL_EMAIL, ADMIN_EMAIL]);

it('el código del correo nuevo vence, admite 5 intentos y no se reenvía antes de un minuto', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL));
    $pide = fn () => $this->postJson('/api/v1/me/email', ['email' => 'nuevo@escudo.test', 'current_password' => DEMO_PASSWORD], $h);
    $pide()->assertNoContent();
    $pide()->assertStatus(422)->assertJsonPath('errors.email.0', 'Ya te enviamos un código. Puedes pedir otro en un minuto.');
    $code = emailChangeCode('nuevo@escudo.test');
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/me/email/confirm', ['code' => $code === '000000' ? '111111' : '000000'], $h)->assertStatus(422);
    }
    $this->postJson('/api/v1/me/email/confirm', ['code' => $code], $h)->assertStatus(422)->assertJsonPath('errors.code.0', 'Hubo demasiados intentos. Pide el cambio de nuevo.');

    $pide()->assertNoContent();
    $code = emailChangeCode('nuevo@escudo.test');
    $this->travel(11)->minutes();
    $this->postJson('/api/v1/me/email/confirm', ['code' => $code], $h)->assertStatus(422)->assertJsonPath('errors.code.0', 'El código venció o ya se usó. Pide el cambio de nuevo.');
    expect(userRow(ESENCIAL_EMAIL))->not->toBeNull();
});

it('si el correo con el código no sale, lo dice y se puede pedir otro', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL));
    Log::spy();
    app()->instance(MailChannel::class, brokenMail());
    $this->postJson('/api/v1/me/email', ['email' => 'nuevo@escudo.test', 'current_password' => DEMO_PASSWORD], $h)->assertStatus(502)->assertJsonPath('type', 'mail_failed');
    Log::shouldHaveReceived('warning')->once();
    app()->forgetInstance(MailChannel::class);
    $this->postJson('/api/v1/me/email', ['email' => 'nuevo@escudo.test', 'current_password' => DEMO_PASSWORD], $h)->assertNoContent();
});

it('al cambiar la contraseña o el correo se anulan los pedidos pendientes', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL));
    // Quien tuvo la contraseña pidió cambiar el correo; la dueña de la cuenta la recupera y ese pedido ya no sirve.
    $this->postJson('/api/v1/me/email', ['email' => 'intruso@escudo.test', 'current_password' => DEMO_PASSWORD], $h)->assertNoContent();
    $code = emailChangeCode('intruso@escudo.test');
    $this->postJson('/api/v1/auth/password/forgot', ['email' => ESENCIAL_EMAIL])->assertStatus(202);
    $token = linkTokenFor(ESENCIAL_EMAIL);
    $this->postJson('/api/v1/me/password', ['current_password' => DEMO_PASSWORD, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'], $h)->assertNoContent();
    $this->postJson('/api/v1/me/email/confirm', ['code' => $code], $h)->assertStatus(422);
    $this->getJson("/api/v1/auth/links/{$token}")->assertStatus(410);
});

it('un enlace de recuperar enviado al correo anterior deja de servir al cambiar de correo', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL));
    $this->postJson('/api/v1/auth/password/forgot', ['email' => ESENCIAL_EMAIL])->assertStatus(202);
    $token = linkTokenFor(ESENCIAL_EMAIL);
    $this->postJson('/api/v1/me/email', ['email' => 'nuevo@escudo.test', 'current_password' => DEMO_PASSWORD], $h)->assertNoContent();
    $this->postJson('/api/v1/me/email/confirm', ['code' => emailChangeCode('nuevo@escudo.test')], $h)->assertOk();
    $this->getJson("/api/v1/auth/links/{$token}")->assertStatus(410);
});

it('recuperar la contraseña cierra las sesiones, avisa por correo y no salta los dos pasos (empresa y superadmin)', function (string $email) {
    $h = authHeaders(tokenFor($email));
    $id = userRow($email)->id;
    $medias = passwordLogin($email)->assertOk()->json('mfa_challenge_id');   // ingreso a medias con la contraseña anterior
    $this->postJson('/api/v1/auth/password/forgot', ['email' => $email])->assertStatus(202);
    $token = linkTokenFor($email);
    $this->travel(1)->minutes();
    $this->postJson("/api/v1/auth/links/{$token}/password", ['password' => 'OtraClave2026', 'password_confirmation' => 'OtraClave2026'])->assertOk();

    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo($email) && $m->title === 'Cambiaste tu contraseña');
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $id)->count())->toBe(0);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/me', $h)->assertUnauthorized();
    DB::connection('pgsql')->update("update users set password_changed_at = now() + interval '1 second' where id = ?", [$id]);   // now() no avanza dentro de la transacción de la prueba
    $this->postJson('/api/v1/auth/mfa/verify', ['mfa_challenge_id' => $medias, 'code' => '123456'])->assertStatus(401)->assertJsonPath('type', 'mfa_challenge_expired');
    passwordLogin($email)->assertStatus(401);
    $r = passwordLogin($email, 'OtraClave2026')->assertOk();
    expect($r->json('mfa_required'))->toBeTrue()->and($r->json('mfa_setup_required'))->toBeFalse()->and($r->json('token'))->toBeNull();
})->with([ESENCIAL_EMAIL, ADMIN_EMAIL]);

it('el enlace de recuperar vence a los 60 minutos', function () {
    $this->postJson('/api/v1/auth/password/forgot', ['email' => ADMIN_EMAIL])->assertStatus(202);
    $token = linkTokenFor(ADMIN_EMAIL);
    $this->travel(61)->minutes();
    $this->postJson("/api/v1/auth/links/{$token}/password", ['password' => 'OtraClave2026', 'password_confirmation' => 'OtraClave2026'])->assertStatus(410);
});

it('el Dueño reinicia los dos pasos de alguien de una empresa que perdió el celular', function () {
    // La plataforma lee por otra conexión: los dos pasos se dejan activos de verdad y se restauran al final.
    $p = DB::connection('platform');
    $p->rollBack(0);
    $id = userRow(ESENCIAL_EMAIL)->id;
    $p->update("update users set mfa_enabled = true, mfa_secret = 'x', mfa_recovery_codes = 'y' where id = ?", [$id]);
    try {
        $p->beginTransaction();
        DB::table('personal_access_tokens')->insert(['id' => (string) Str::uuid7(), 'tokenable_type' => User::class, 'tokenable_id' => $id, 'name' => 'web', 'token' => str_repeat('a', 64), 'abilities' => '["*"]']);
        $account = $p->selectOne('select account_id from companies where id = ?', [AGRO_ID])->account_id;
        $h = authHeaders(tokenFor(ADMIN_EMAIL));
        $uri = "/api/v1/internal/accounts/{$account}/companies/".AGRO_ID.'/mfa-reset';
        $this->postJson($uri, ['email' => ESENCIAL_EMAIL], $h)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson($uri, ['email' => PROFESIONAL_EMAIL, 'reason' => 'Perdió el celular'], $h)->assertStatus(422)->assertJsonValidationErrors('email');   // es de otra empresa
        $this->postJson($uri, ['email' => strtoupper(ESENCIAL_EMAIL), 'reason' => 'Perdió el celular'], $h)->assertNoContent();

        $u = userById($id);
        expect($u->mfa_enabled)->toBeFalse()->and($u->mfa_secret)->toBeNull()->and($u->mfa_recovery_codes)->toBeNull()
            ->and(DB::table('personal_access_tokens')->where('tokenable_id', $id)->count())->toBe(0);
        Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo(ESENCIAL_EMAIL) && $m->title === 'Reiniciamos tu verificación en dos pasos');
        $log = $p->selectOne("select reason, changes from audit_logs where action = 'mfa_reset' and entity_id = ?", [$id]);
        expect($log->reason)->toBe('Perdió el celular')->and(json_decode($log->changes, true)['account_id'])->toBe($account);
        expect(passwordLogin(ESENCIAL_EMAIL)->assertOk()->json('mfa_setup_required'))->toBeTrue();   // su rol la exige: la activa de nuevo
    } finally {
        DB::connection('pgsql')->rollBack(0);
        $p->rollBack(0);
        $p->update('update users set mfa_enabled = false, mfa_secret = null, mfa_recovery_codes = null where id = ?', [$id]);
    }
});

it('el Dueño reinicia los dos pasos de alguien del equipo, pero no los suyos; Soporte no puede', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $me = userRow(ADMIN_EMAIL)->id;
    $this->postJson("/api/v1/internal/team/{$me}/mfa-reset", ['reason' => 'Perdí el celular'], $h)->assertStatus(422)->assertJsonValidationErrors('action');
    $id = DB::connection('platform')->selectOne("insert into users (email, full_name, status, is_platform_staff, platform_role, mfa_enabled, mfa_secret)
        values ('beto@escudo.test', 'Beto Soporte', 'active', true, 'support', true, 'x') returning id")->id;
    $this->postJson("/api/v1/internal/team/{$id}/mfa-reset", ['reason' => 'Perdió el celular'], $h)->assertNoContent();
    expect(userById($id)->mfa_enabled)->toBeFalse();
    $this->postJson("/api/v1/internal/team/{$id}/mfa-reset", ['reason' => 'Perdió el celular'], $h)->assertStatus(422);   // ya no la tiene

    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$me]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$me]);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/internal/team/{$id}/mfa-reset", ['reason' => 'Perdió el celular'], $h)->assertForbidden();
});

it('«Olvidé mi contraseña» no revela si el correo existe y el enlace sirve una vez', function () {
    $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nadie@escudo.test'])->assertStatus(202);
    Mail::assertNothingSent();

    $this->postJson('/api/v1/auth/password/forgot', ['email' => ESENCIAL_EMAIL])->assertStatus(202);
    $token = linkTokenFor(ESENCIAL_EMAIL);
    expect($this->getJson("/api/v1/auth/links/{$token}")->json('data.purpose'))->toBe('reset');
    $this->postJson("/api/v1/auth/links/{$token}/password", ['password' => 'OtraClave2026', 'password_confirmation' => 'OtraClave2026'])->assertOk();
    expect(Hash::check('OtraClave2026', userRow(ESENCIAL_EMAIL)->password_hash))->toBeTrue();
    $this->postJson("/api/v1/auth/links/{$token}/password", ['password' => 'OtraClave2026', 'password_confirmation' => 'OtraClave2026'])->assertStatus(410);
});

it('el Dueño invita al equipo; la persona crea su contraseña; Soporte no administra ni publica', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->postJson('/api/v1/internal/team', ['full_name' => 'Ana Soporte', 'email' => ESENCIAL_EMAIL, 'platform_role' => 'support'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('email');   // ya es usuario de empresa
    $id = $this->postJson('/api/v1/internal/team', ['full_name' => 'Ana Soporte', 'email' => 'ana@escudo.test', 'platform_role' => 'support'], $h)
        ->assertCreated()->json('data.id');
    expect(collect($this->getJson('/api/v1/internal/team', $h)->json('data'))->firstWhere('id', $id)['status'])->toBe('invited');

    $token = linkTokenFor('ana@escudo.test');
    expect($this->getJson("/api/v1/auth/links/{$token}")->json('data'))->toMatchArray(['purpose' => 'team', 'role' => 'Soporte de la plataforma']);
    $this->postJson("/api/v1/auth/links/{$token}/password", ['password' => 'ClaveAna2026', 'password_confirmation' => 'ClaveAna2026'])->assertOk();
    $ana = userRow('ana@escudo.test');
    expect($ana->status)->toBe('active')->and($ana->platform_role)->toBe('support');

    // Soporte entra al panel pero no a lo reservado al Dueño (se prueba pasando al Dueño a Soporte en esta transacción).
    $admin = userRow(ADMIN_EMAIL)->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$admin]);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/internal/notifications', $h)->assertOk();
    $this->getJson('/api/v1/internal/team', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/site/leads/export', $h)->assertForbidden();
});

it('no se queda sin Dueño ni se desactiva a sí mismo', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $me = userRow(ADMIN_EMAIL)->id;
    $this->postJson("/api/v1/internal/team/{$me}/disable", [], $h)->assertStatus(422);
    $this->patchJson("/api/v1/internal/team/{$me}", ['platform_role' => 'support'], $h)->assertStatus(422);
});

it('SCR-USR-05: guarda el idioma de la interfaz (es-PE, es, en) y rechaza códigos no disponibles', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL));
    $this->patchJson('/api/v1/me/profile', ['locale' => 'en-US'], $h)->assertStatus(422)->assertJsonValidationErrors('locale');
    foreach (['es', 'en', 'es-PE'] as $loc) {
        $this->patchJson('/api/v1/me/profile', ['locale' => $loc], $h)->assertNoContent();
        expect(userRow(ESENCIAL_EMAIL)->locale)->toBe($loc);
    }
    $this->patchJson('/api/v1/me/profile', [], $h)->assertStatus(422)->assertJsonValidationErrors('full_name');
});
