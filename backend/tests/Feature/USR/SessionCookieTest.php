<?php

// docs/10 §5 y §6: la sesión de la web viaja en una cookie HttpOnly (escudo_session) con su token CSRF (XSRF-TOKEN).

use App\Core\Http\Middleware\SessionCookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Petición JSON con cookies y cabeceras explícitas (sin Authorization). */
function cookieCall(string $method, string $uri, array $cookies, array $headers = [], array $data = []): TestResponse
{
    app('auth')->forgetGuards();
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    foreach ($headers as $k => $v) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
    }

    return test()->call($method, $uri, [], $cookies, [], $server, $data ? json_encode($data) : null);
}

/** Ingreso completo desde la web (con el paso de MFA si la persona lo tiene), pidiendo la sesión en cookie. */
function cookieSignIn(array $cookies): TestResponse
{
    $h = ['X-Session-Cookie' => '1'];
    $res = cookieCall('POST', '/api/v1/auth/login', $cookies, $h, ['email' => ESENCIAL_EMAIL, 'password' => DEMO_PASSWORD])->assertOk();
    if (! $res->json('mfa_required')) {
        return $res;
    }
    $challenge = $res->json('mfa_challenge_id');
    $userId = DB::selectOne('select id from app_auth_lookup_user(?)', [ESENCIAL_EMAIL])->id;
    if ($res->json('mfa_setup_required')) {
        $secret = cookieCall('POST', '/api/v1/auth/mfa/setup', [], [], ['mfa_challenge_id' => $challenge])->assertOk()->json('secret');
        mfaSecrets()[ESENCIAL_EMAIL] = $secret;

        return cookieCall('POST', '/api/v1/auth/mfa/confirm', [], $h, ['mfa_challenge_id' => $challenge, 'code' => totpFor($userId, $secret), 'email_code' => mfaEmailCodeForTests($challenge)])->assertOk();
    }

    return cookieCall('POST', '/api/v1/auth/mfa/verify', $cookies, $h, ['mfa_challenge_id' => $challenge, 'code' => totpFor($userId, mfaSecrets()[ESENCIAL_EMAIL])])->assertOk();
}

/** @return array{0: string, 1: string} token de sesión y token CSRF que dejó el ingreso */
function cookieLogin(): array
{
    $res = cookieSignIn([]);
    expect($res->json('token'))->toBeNull()->and($res->json('session'))->toBe('cookie');
    $session = $res->getCookie(SessionCookie::SESSION, false);
    $xsrf = $res->getCookie(SessionCookie::XSRF, false);
    expect($session)->not->toBeNull()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getSameSite())->toBe('lax')
        ->and($session->getPath())->toBe('/api')
        ->and($session->getExpiresTime())->toBe(0)   // de sesión: se va al cerrar el navegador
        ->and($xsrf->isHttpOnly())->toBeFalse();

    return [$session->getValue(), $xsrf->getValue()];
}

it('al ingresar desde la web el token va en una cookie HttpOnly y no en la respuesta', function () {
    [$session, $xsrf] = cookieLogin();
    expect($session)->toContain('|')->and(strlen($xsrf))->toBe(40);

    // Con la cookie se usa la API sin cabecera Authorization (la marca «cookie» se ignora).
    cookieCall('GET', '/api/v1/me', [SessionCookie::SESSION => $session])->assertOk()->assertJsonPath('email', ESENCIAL_EMAIL);
    cookieCall('GET', '/api/v1/me', [SessionCookie::SESSION => $session], ['Authorization' => 'Bearer cookie'])->assertOk();

    // Sin la cabecera X-Session-Cookie (apps, integraciones y las demás pruebas) el token sigue llegando en la respuesta.
    expect(loginAs(ESENCIAL_EMAIL))->toContain('|');
});

it('las escrituras con la cookie exigen el token CSRF', function () {
    [$session, $xsrf] = cookieLogin();
    $cookies = [SessionCookie::SESSION => $session, SessionCookie::XSRF => $xsrf];

    cookieCall('POST', '/api/v1/me/notifications/read-all', $cookies)->assertStatus(419)->assertJsonPath('title', 'Vuelve a cargar la página');
    cookieCall('POST', '/api/v1/me/notifications/read-all', $cookies, ['X-XSRF-TOKEN' => 'otro-valor', 'X-Company-Id' => AGRO_ID])->assertStatus(419);
    cookieCall('POST', '/api/v1/me/notifications/read-all', $cookies, ['X-XSRF-TOKEN' => $xsrf, 'X-Company-Id' => AGRO_ID])->assertSuccessful();
});

it('cerrar sesión borra las cookies y el token deja de servir', function () {
    [$session, $xsrf] = cookieLogin();
    $cookies = [SessionCookie::SESSION => $session, SessionCookie::XSRF => $xsrf];

    $out = cookieCall('POST', '/api/v1/auth/logout', $cookies, ['X-XSRF-TOKEN' => $xsrf])->assertNoContent();
    expect($out->getCookie(SessionCookie::SESSION, false)?->getValue())->toBe('')
        ->and($out->getCookie(SessionCookie::SESSION, false)?->getExpiresTime())->toBeLessThan(time());
    cookieCall('GET', '/api/v1/me', [SessionCookie::SESSION => $session])->assertUnauthorized();
});

it('una cookie vieja no impide volver a ingresar', function () {
    cookieSignIn([SessionCookie::SESSION => '1|vieja'])->assertJsonPath('session', 'cookie');
});
