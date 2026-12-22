<?php

// Revisión de seguridad (21/12): el captcha y el antivirus se encienden desde Panel › Proveedores y claves, y las
// cuentas de prueba de producción se pueden dar de baja desde la consola (escudo:cuenta-prueba borrar).

use App\Core\Support\Antivirus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->providers = DB::connection('platform')->select("select * from platform_providers where code in ('captcha', 'antivirus')");
    Cache::forget('antivirus:wanted');
    Cache::forget('antivirus:ping');
    Cache::forget('antivirus:ready');
});

afterEach(function () {
    foreach ($this->providers as $p) {
        DB::connection('platform')->update('update platform_providers set provider = ?, mode = ?, settings = ?::jsonb, secret_enc = ?, secret_hint = ?, last_tested_at = null where code = ?',
            [$p->provider, $p->mode, $p->settings, $p->secret_enc, $p->secret_hint, $p->code]);
    }
    Cache::forget('antivirus:wanted');
    Cache::forget('antivirus:ping');
    Cache::forget('antivirus:ready');
});

function capForm(array $extra = []): array
{
    return $extra + ['request_type' => 'contact', 'full_name' => 'Lucía Persona', 'email' => 'lucia@prueba.test', 'company_name' => 'Empresa Real', 'privacy_consent' => true, '_elapsed_ms' => 9000];
}

it('el captcha se enciende desde el panel con sus claves y desde ahí se exige en los formularios públicos', function () {
    Mail::fake();
    config(['escudo.form_shield.turnstile_secret' => '', 'escudo.form_shield.turnstile_site_key' => '']);
    Http::fake(['challenges.cloudflare.com/*' => fn ($req) => Http::response(
        $req['secret'] !== 'secreto-panel' ? ['success' => false, 'error-codes' => ['invalid-input-secret']]
            : ($req['response'] === 'token-bueno' ? ['success' => true] : ['success' => false, 'error-codes' => ['invalid-input-response']]))]);
    $h = authHeaders(tokenFor(ADMIN_EMAIL));

    // Apagado: sin captcha.
    $this->getJson('/api/v1/public/form-shield')->assertOk()->assertJsonPath('data.turnstile_site_key', null);
    $p = collect($this->getJson('/api/v1/internal/providers', $h)->assertOk()->json('data'))->firstWhere('code', 'captcha');
    expect($p['testable'])->toBeTrue()->and($p['live'])->toBeFalse();

    // Sin la clave del sitio no pasa a «Encendido».
    $this->putJson('/api/v1/internal/providers/captcha', ['provider' => 'turnstile', 'mode' => 'live', 'settings' => [], 'secrets' => ['secret_key' => 'secreto-panel']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('mode');
    // Clave secreta equivocada: la prueba lo dice.
    $this->putJson('/api/v1/internal/providers/captcha', ['provider' => 'turnstile', 'mode' => 'test', 'settings' => ['site_key' => 'clave-sitio'], 'secrets' => ['secret_key' => 'otra']], $h)->assertOk();
    $this->postJson('/api/v1/internal/providers/captcha/test', [], $h)->assertOk()->assertJsonPath('data.ok', false);
    // Clave buena: se verifica y se enciende.
    $this->putJson('/api/v1/internal/providers/captcha', ['provider' => 'turnstile', 'mode' => 'live', 'settings' => ['site_key' => 'clave-sitio'], 'secrets' => ['secret_key' => 'secreto-panel']], $h)
        ->assertOk()->assertJsonPath('data.live', true);
    $this->postJson('/api/v1/internal/providers/captcha/test', [], $h)->assertOk()->assertJsonPath('data.ok', true);
    $list = $this->getJson('/api/v1/internal/providers', $h)->json('data');
    expect(json_encode($list))->not->toContain('secreto-panel');

    $this->getJson('/api/v1/public/form-shield')->assertOk()->assertJsonPath('data.turnstile_site_key', 'clave-sitio');
    $this->postJson('/api/v1/public/demo-requests', capForm())->assertStatus(422)->assertJsonValidationErrors('captcha');
    $this->postJson('/api/v1/public/demo-requests', capForm(['cf_token' => 'token-malo']))->assertStatus(422);
    $this->postJson('/api/v1/public/demo-requests', capForm(['cf_token' => 'token-bueno']))->assertCreated();

    // Solo el Dueño lo cambia.
    $this->putJson('/api/v1/internal/providers/captcha', ['provider' => 'turnstile', 'mode' => 'test', 'settings' => [], 'secrets' => []], authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))
        ->assertForbidden();
});

it('el antivirus se enciende con un botón del panel: el servidor lo levanta y las subidas se revisan cuando responde', function () {
    config(['escudo.antivirus.host' => '']);
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $p = collect($this->getJson('/api/v1/internal/providers', $h)->assertOk()->json('data'))->firstWhere('code', 'antivirus');
    expect($p['fields'])->toBe([])->and($p['secret_fields'])->toBe([])->and($p['notice'])->toContain('2 GB');

    // Apagado: el vigilante del servidor lee «off» y no se revisan las subidas.
    $this->artisan('escudo:antivirus:wanted')->expectsOutput('off')->assertExitCode(0);
    expect(Antivirus::enabled())->toBeFalse();
    $this->postJson('/api/v1/internal/providers/antivirus/test', [], $h)->assertOk()->assertJsonPath('data.ok', null)
        ->assertJsonPath('data.message', fn ($m) => str_contains($m, 'apagado'));

    // Encendido sin claves: basta con el modo.
    $this->putJson('/api/v1/internal/providers/antivirus', ['provider' => 'clamav', 'mode' => 'live', 'settings' => [], 'secrets' => []], $h)
        ->assertOk()->assertJsonPath('data.live', true);
    $this->artisan('escudo:antivirus:wanted')->expectsOutput('on')->assertExitCode(0);
    // Mientras el contenedor arranca (clamd no responde) las subidas siguen como antes, sin rechazarse.
    expect(Antivirus::enabled())->toBeFalse();
    $this->postJson('/api/v1/internal/providers/antivirus/test', [], $h)->assertOk()->assertJsonPath('data.ok', null)
        ->assertJsonPath('data.message', fn ($m) => str_contains($m, 'Encendiéndose'));

    // Ya respondió una vez: desde ahí, si deja de responder, las subidas se detienen (no se guarda nada sin revisar).
    Cache::forever('antivirus:ready', now()->toIso8601String());
    expect(Antivirus::enabled())->toBeTrue();

    // Al apagarlo, se deja de revisar y se olvida la marca.
    $this->putJson('/api/v1/internal/providers/antivirus', ['provider' => 'clamav', 'mode' => 'test', 'settings' => [], 'secrets' => []], $h)->assertOk();
    expect(Antivirus::enabled())->toBeFalse()->and(Cache::get('antivirus:ready'))->toBeNull();
    $this->artisan('escudo:antivirus:wanted')->expectsOutput('off');
});

it('«borrar» solo da de baja cuentas @example.com: la cuenta no puede entrar y pierde la excepción de 2FA', function () {
    $this->artisan('escudo:cuenta-prueba', ['accion' => 'borrar', 'email' => ADMIN_EMAIL])
        ->expectsOutputToContain('Solo se borran cuentas de prueba')->assertExitCode(1);

    $db = DB::connection('platform');
    $db->beginTransaction();
    try {
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'duenio', 'email' => 'borrar.prueba@example.com', 'nombre' => 'Dueño de prueba'])->assertExitCode(0);
        $id = $db->selectOne("select id from users where email = 'borrar.prueba@example.com'")->id;
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'borrar', 'email' => 'borrar.prueba@example.com'])
            ->expectsOutputToContain('quedó dada de baja')->assertExitCode(0);
        $u = $db->selectOne('select email, status, mfa_exempt, password_hash, deleted_at from users where id = ?', [$id]);
        expect($u->status)->toBe('disabled')->and($u->mfa_exempt)->toBeFalse()->and($u->password_hash)->toBeNull()
            ->and($u->deleted_at)->not->toBeNull()->and($u->email)->toStartWith('borrado+');
        expect($db->selectOne("select count(*) as n from audit_logs where action = 'test_account_removed' and entity_id = ?", [$id])->n)->toBe(1);
        $this->postJson('/api/v1/auth/login', ['email' => 'borrar.prueba@example.com', 'password' => DEMO_PASSWORD])->assertUnauthorized();
    } finally {
        $db->rollBack();
    }
});
