<?php

// Formularios públicos contra robots (FormShield): tiempo mínimo de llenado, enlaces en el nombre o el mensaje,
// captcha opcional de Cloudflare y tope de avisos al equipo.

use App\Modules\WEB\Mail\SiteRequestMail;
use App\Modules\WEB\Services\FormShield;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

// El correo de ventas se cambia por la conexión 'platform' (fuera de la transacción de la prueba) y se restaura al final.
beforeEach(function () {
    $this->sales = DB::connection('platform')->selectOne('select sales_email from site_settings where singleton')->sales_email;
    DB::connection('platform')->update("update site_settings set sales_email = 'ventas@escudo.test' where singleton");
});

afterEach(function () {
    DB::connection('platform')->update('update site_settings set sales_email = ? where singleton', [$this->sales]);
});

function shieldForm(array $extra = []): array
{
    return $extra + ['request_type' => 'contact', 'full_name' => 'Lucía Persona', 'email' => 'lucia@prueba.test', 'company_name' => 'Empresa Real', 'privacy_consent' => true, '_elapsed_ms' => 9000];
}

it('descarta sin guardar lo que llega demasiado rápido, sin tiempo (en producción) o con enlaces', function () {
    Mail::fake();
    $this->postJson('/api/v1/public/demo-requests', shieldForm(['_elapsed_ms' => 300]))->assertCreated()->assertJsonPath('data.ok', true);
    $this->postJson('/api/v1/public/demo-requests', shieldForm(['full_name' => 'Gana dinero https://spam.test']))->assertCreated()->assertJsonPath('data.ok', true);
    $this->postJson('/api/v1/public/demo-requests', shieldForm(['message' => 'http://a.test http://b.test http://c.test']))->assertCreated();
    config(['escudo.form_shield.require_timing' => true]);
    $this->postJson('/api/v1/public/demo-requests', collect(shieldForm())->except('_elapsed_ms')->all())->assertCreated()->assertJsonPath('data.ok', true);

    // Respuesta de «recibido» sin id: no se guardó nada ni salió ningún correo.
    Mail::assertNothingSent();

    // Una persona que tardó en llenarlo sí pasa.
    $this->postJson('/api/v1/public/demo-requests', shieldForm())->assertCreated()->assertJsonStructure(['data' => ['id']]);
    Mail::assertSent(SiteRequestMail::class);
});

it('con captcha configurado lo exige y lo valida con Cloudflare', function () {
    Mail::fake();
    config(['escudo.form_shield.turnstile_secret' => 'secreto-de-prueba', 'escudo.form_shield.turnstile_site_key' => 'clave-publica']);
    Http::fake(['challenges.cloudflare.com/*' => fn ($req) => Http::response(['success' => $req['response'] === 'token-bueno'])]);

    $this->getJson('/api/v1/public/form-shield')->assertOk()->assertJsonPath('data.turnstile_site_key', 'clave-publica');
    $this->postJson('/api/v1/public/demo-requests', shieldForm())->assertStatus(422)->assertJsonValidationErrors('captcha');
    $this->postJson('/api/v1/public/demo-requests', shieldForm(['cf_token' => 'token-malo']))->assertStatus(422);
    $this->postJson('/api/v1/public/demo-requests', shieldForm(['cf_token' => 'token-bueno']))->assertCreated()->assertJsonStructure(['data' => ['id']]);
});

it('el mismo correo no vuelve a avisar al equipo y hay tope de avisos por hora', function () {
    Mail::fake();
    $this->postJson('/api/v1/public/demo-requests', shieldForm())->assertCreated();
    $this->postJson('/api/v1/public/demo-requests', shieldForm())->assertCreated();
    // Las dos respuestas al visitante salen; al equipo, un solo aviso.
    expect(collect(Mail::sent(SiteRequestMail::class))->filter(fn ($m) => $m->hasTo('lucia@prueba.test'))->count())->toBe(2);
    expect(collect(Mail::sent(SiteRequestMail::class))->filter(fn ($m) => $m->hasTo('ventas@escudo.test'))->count())->toBe(1);

    config(['escudo.form_shield.team_alerts_per_hour' => 2]);
    expect(FormShield::teamAlert('prueba', null))->toBeTrue()
        ->and(FormShield::teamAlert('prueba', null))->toBeTrue()
        ->and(FormShield::teamAlert('prueba', null))->toBeFalse();
});
