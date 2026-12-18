<?php

// Datos externos que se pueden llenar sin tocar el servidor: Google (agenda y reseñas) y correo saliente (Elastic Email u
// otro SMTP) en Panel › Proveedores y claves; cuenta de Nubefact de cada empresa en Comprobantes; conectores de Nubefact y
// Culqi hechos pero apagados (siguen el manual y el pago manual); plazos de la firma y de la clave médica por empresa.
// Nada sale a internet (Http::fake).

use App\Core\Auth\Permissions;
use App\Core\Support\LegalParams;
use App\Core\Support\PanelMail;
use App\Core\Support\Providers;
use App\Core\Support\Soles;
use App\Core\Tenancy\CompanyContext;
use App\Modules\AUL\Invoicing\NubefactInvoiceProvider;
use App\Modules\AUL\Payments\CulqiGateway;
use App\Modules\AUL\Payments\Gateways;
use App\Modules\VUL\MedicalAccess;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->providerRows = DB::connection('platform')->select("select * from platform_providers where code in ('google', 'email')");
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source, company_enabled from feature_flags where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled', company_enabled = true where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->providerRows as $p) {
        $db->update('update platform_providers set provider = ?, mode = ?, settings = ?::jsonb, secret_enc = ?, secret_hint = ?, last_tested_at = ?, last_test_ok = ?, last_test_message = ? where code = ?',
            [$p->provider, $p->mode, $p->settings, $p->secret_enc, $p->secret_hint, $p->last_tested_at, $p->last_test_ok === null ? null : ($p->last_test_ok ? 'true' : 'false'), $p->last_test_message, $p->code]);
    }
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ?, company_enabled = ? where id = ?', [$f->mode, $f->source, $f->company_enabled ? 'true' : 'false', $f->id]);
    }
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('correo saliente: se valida, la clave no vuelve al navegador y, activo, reemplaza la configuración del servidor', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->putJson('/api/v1/internal/providers/email', ['provider' => 'elastic_email', 'mode' => 'live', 'settings' => ['host' => 'smtp.elasticemail.com'], 'secrets' => []], $h)
        ->assertStatus(422)->assertJsonValidationErrors('mode');
    $this->putJson('/api/v1/internal/providers/email', ['provider' => 'elastic_email', 'mode' => 'test', 'settings' => ['host' => 'https://smtp', 'port' => 'x'], 'secrets' => []], $h)
        ->assertStatus(422);
    $this->putJson('/api/v1/internal/providers/email', ['provider' => 'elastic_email', 'mode' => 'live',
        'settings' => ['host' => 'smtp.elasticemail.com', 'port' => '2525', 'username' => 'cuenta@escudo.test', 'from_address' => 'avisos@escudo.test', 'from_name' => 'EscudoSST'],
        'secrets' => ['password' => 'clave-smtp-4321']], $h)->assertOk()->assertJsonPath('data.live', true);

    $p = collect($this->getJson('/api/v1/internal/providers', $h)->assertOk()->json('data'))->firstWhere('code', 'email');
    expect($p['secrets_set']['password'])->toBe('••••4321')->and(json_encode($p))->not->toContain('clave-smtp-4321')->and($p['testable'])->toBeTrue();

    $before = config('mail.default');
    PanelMail::apply();
    expect(config('mail.default'))->toBe('panel_smtp')->and(config('mail.mailers.panel_smtp.host'))->toBe('smtp.elasticemail.com')
        ->and(config('mail.mailers.panel_smtp.port'))->toBe(2525)->and(config('mail.mailers.panel_smtp.password'))->toBe('clave-smtp-4321')
        ->and(config('mail.from.address'))->toBe('avisos@escudo.test');
    config(['mail.default' => $before]);

    // Desactivado: se queda la del servidor.
    $this->putJson('/api/v1/internal/providers/email', ['provider' => 'elastic_email', 'mode' => 'test', 'settings' => $p['settings'], 'secrets' => []], $h)->assertOk();
    PanelMail::apply();
    expect(config('mail.default'))->toBe($before);
});

it('Google: lo cargado en el panel manda sobre las variables del servidor; sin activar, rige el servidor', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    config(['escudo.google.client_id' => 'servidor.apps.googleusercontent.com', 'escudo.google.places_api_key' => null]);
    $this->putJson('/api/v1/internal/providers/google', ['provider' => 'google', 'mode' => 'live', 'settings' => ['client_id' => 'otro-id'], 'secrets' => ['client_secret' => 's']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('settings.client_id');
    $this->putJson('/api/v1/internal/providers/google', ['provider' => 'google', 'mode' => 'live', 'settings' => ['client_id' => 'panel.apps.googleusercontent.com'],
        'secrets' => ['client_secret' => 'secreto-g', 'places_api_key' => 'llave-places']], $h)->assertOk()->assertJsonPath('data.live', true);

    expect(Providers::value('google', 'client_id', config('escudo.google.client_id')))->toBe('panel.apps.googleusercontent.com')
        ->and(Providers::value('google', 'places_api_key'))->toBe('llave-places');
    $p = collect($this->getJson('/api/v1/internal/providers', $h)->json('data'))->firstWhere('code', 'google');
    expect($p['webhook_url'])->toEndWith('/api/v1/public/demo/google/callback');

    $this->putJson('/api/v1/internal/providers/google', ['provider' => 'google', 'mode' => 'test', 'settings' => ['client_id' => 'panel.apps.googleusercontent.com'], 'secrets' => []], $h)->assertOk();
    expect(Providers::value('google', 'client_id', config('escudo.google.client_id')))->toBe('servidor.apps.googleusercontent.com');
});

it('Comprobantes: la empresa guarda su cuenta de Nubefact (el token nunca vuelve) y, sin activar, se sigue emitiendo a mano', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->putJson('/api/v1/vta/einvoice/account', ['api_url' => 'http://inseguro', 'token' => 'x'], $h)->assertStatus(422)->assertJsonValidationErrors('api_url');
    $this->putJson('/api/v1/vta/einvoice/account', ['api_url' => 'https://api.nubefact.com/api/v1/abc-123', 'token' => 'tok-nube-777'], $h)
        ->assertOk()->assertJsonPath('data.token_set', true)->assertJsonPath('data.enabled', false);
    // Token vacío: se conserva.
    $this->putJson('/api/v1/vta/einvoice/account', ['api_url' => 'https://api.nubefact.com/api/v1/abc-456', 'token' => null], $h)->assertOk()->assertJsonPath('data.token_set', true);

    $d = $this->getJson('/api/v1/vta/einvoice', $h)->assertOk()->json('data');
    expect($d['account']['api_url'])->toBe('https://api.nubefact.com/api/v1/abc-456')->and(json_encode($d))->not->toContain('tok-nube-777')
        ->and(array_keys($d['providers']))->toBe(['manual']);
    $this->postJson('/api/v1/vta/einvoice/series', ['document_type' => 'receipt', 'series' => 'B001', 'provider' => 'nubefact'], $h)->assertStatus(422);

    $gw = collect($this->getJson('/api/v1/vta/gateway', $h)->assertOk()->json('data.providers'))->firstWhere('code', 'culqi');
    expect($gw['integrated'])->toBeFalse()->and($gw['prepared'])->toBeTrue()->and(Gateways::integrated('culqi'))->toBeFalse();
});

it('Nubefact (preparado): arma la boleta y la nota de crédito, traduce la respuesta de SUNAT y usa el token de la empresa', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->putJson('/api/v1/vta/einvoice/account', ['api_url' => 'https://api.nubefact.com/api/v1/ruta-prueba', 'token' => 'tok-nube-777'], $h)->assertOk();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    Http::fake(['api.nubefact.com/*' => Http::sequence()
        ->push(['aceptada_por_sunat' => true, 'sunat_description' => 'La Boleta numero B001-7, ha sido aceptada', 'sunat_responsecode' => '0', 'codigo_hash' => 'h1', 'enlace' => 'https://x/1'])
        ->push(['aceptada_por_sunat' => false, 'sunat_responsecode' => '2017', 'sunat_description' => 'El número de documento del receptor no existe'])
        ->push(['errors' => 'El token no es válido', 'codigo' => 10], 401)]);

    $doc = (object) ['document_type' => 'receipt', 'series' => 'B001', 'number' => 7, 'issue_date' => '2026-12-10', 'customer_document_type' => 'DNI',
        'customer_document_number' => Crypt::encryptString('45678912'), 'customer_name' => 'Ana Torres', 'customer_address' => null,
        'taxable_amount' => 100.00, 'igv_amount' => 18.00, 'total' => 118.00,
        'lines' => json_encode([['description' => 'Primeros auxilios', 'quantity' => 1, 'unit_price' => 118, 'taxable_amount' => 100, 'igv_amount' => 18, 'total' => 118]])];
    $p = new NubefactInvoiceProvider;
    $body = $p->payload($doc, null);
    expect([$body['tipo_de_comprobante'], $body['cliente_tipo_de_documento'], $body['cliente_numero_de_documento'], $body['fecha_de_emision'], $body['total']])
        ->toBe([2, '1', '45678912', '10-12-2026', 118.0])
        ->and($body['items'][0]['valor_unitario'])->toEqual(100)->and($body['items'][0]['precio_unitario'])->toEqual(118);

    $r = $p->issueReceipt($doc, []);
    expect([$r->status, $r->responseCode, $r->hash])->toBe(['accepted', '0', 'h1']);
    expect($p->issueReceipt($doc, [])->status)->toBe('rejected');
    expect(fn () => $p->issueReceipt($doc, []))->toThrow(RuntimeException::class, 'token no es válido');
    Http::assertSent(fn (Request $q) => $q->url() === 'https://api.nubefact.com/api/v1/ruta-prueba' && $q->header('Authorization')[0] === 'Token token="tok-nube-777"');

    $nc = (object) (array) $doc;
    $nc->document_type = 'credit_note';
    $nc->total = 50.0;
    $body = $p->payload($nc, (object) ['document_type' => 'receipt', 'series' => 'B001', 'number' => 7, 'total' => 118.0]);
    expect([$body['tipo_de_comprobante'], $body['documento_que_se_modifica_tipo'], $body['documento_que_se_modifica_numero'], $body['tipo_de_nota_de_credito']])->toBe([3, 2, 7, 9]);
});

it('Culqi (preparada): cobra en céntimos con el token del navegador, traduce rechazos y reembolsos y exige el usuario:clave del webhook', function () {
    Http::fake([
        'api.culqi.com/v2/charges' => Http::sequence()
            ->push(['object' => 'charge', 'id' => 'chr_live_1', 'amount' => 11800, 'outcome' => ['type' => 'venta_exitosa'], 'metadata' => ['order_id' => 'o-1'],
                'source' => ['id' => 'tkn_x', 'iin' => ['card_brand' => 'Visa'], 'last_four' => '1111', 'email' => 'no@guardar.com']])
            ->push(['object' => 'error', 'type' => 'card_error', 'user_message' => 'Tu tarjeta no tiene fondos suficientes.'], 402),
        'api.culqi.com/v2/charges/*' => Http::response(['object' => 'charge', 'id' => 'chr_live_1', 'amount' => 11800, 'total_refunded' => 5000, 'outcome' => ['type' => 'venta_exitosa'], 'metadata' => ['order_id' => 'o-1']]),
        'api.culqi.com/v2/refunds' => Http::response(['object' => 'refund', 'id' => 'ref_1', 'amount' => 5000]),
    ]);
    $g = new CulqiGateway;
    $gw = (object) ['public_key' => 'pk_test_1'];
    $sec = ['secret_key' => 'sk_test_1', 'webhook_secret' => 'escudo:clave-webhook'];
    $charge = ['amount' => Soles::of('118.00'), 'currency' => 'PEN', 'token' => 'tkn_x', 'idempotency_key' => 'k1', 'order_id' => 'o-1', 'order_number' => 'P-1', 'email' => 'a@b.pe', 'description' => 'Curso', 'method' => 'card'];

    $r = $g->createCharge($gw, $sec, $charge);
    expect([$r->status, Soles::str($r->amount), $r->orderRef, $r->cardBrand, $r->cardLast4])->toBe(['succeeded', '118.00', 'o-1', 'Visa', '1111'])
        ->and(json_encode($r->raw))->not->toContain('no@guardar.com');
    Http::assertSent(fn (Request $q) => $q->url() === CulqiGateway::API.'/charges' && $q['amount'] === 11800 && $q['source_id'] === 'tkn_x'
        && $q->header('Authorization')[0] === 'Bearer sk_test_1');
    $f = $g->createCharge($gw, $sec, ['idempotency_key' => 'k2'] + $charge);
    expect([$f->status, $f->message])->toBe(['failed', 'Tu tarjeta no tiene fondos suficientes.']);

    expect($g->getCharge($gw, $sec, 'chr_live_1')->status)->toBe('partially_refunded')
        ->and($g->refund($gw, $sec, 'chr_live_1', Soles::of('50.00'), 'r1', 'pedido')->status)->toBe('succeeded');

    $body = json_encode(['object' => 'event', 'id' => 'evt_1', 'type' => 'charge.creation.succeeded',
        'data' => json_encode(['object' => 'charge', 'id' => 'chr_live_1', 'amount' => 11800, 'outcome' => ['type' => 'venta_exitosa'], 'metadata' => ['order_id' => 'o-1']])]);
    expect($g->verifyWebhook($gw, 'escudo:clave-webhook', $body, ['authorization' => ['Basic '.base64_encode('escudo:clave-webhook')]]))->toBeTrue()
        ->and($g->verifyWebhook($gw, 'escudo:clave-webhook', $body, ['authorization' => ['Basic '.base64_encode('escudo:otra')]]))->toBeFalse()
        ->and($g->verifyWebhook($gw, 'escudo:clave-webhook', $body, []))->toBeFalse();
    $e = $g->parseWebhook($body, []);
    expect([$e->eventId, $e->result->id, $e->result->status, $e->result->orderRef])->toBe(['evt_1', 'chr_live_1', 'succeeded', 'o-1']);
});

it('plazos de la empresa: días de la solicitud de firma y minutos de la clave médica', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $fir = $this->getJson('/api/v1/company-settings/FIR', $h)->assertOk()->json('data');
    expect(collect($fir)->pluck('key')->all())->toBe(['signature_request_ttl_days']);
    $this->putJson('/api/v1/company-settings/signature_request_ttl_days', ['value' => 0], $h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/signature_request_ttl_days', ['value' => 5], $h)->assertOk()->assertJsonPath('data.value', 5);
    $usr = $this->getJson('/api/v1/company-settings/USR', $h)->assertOk()->json('data');
    expect(collect($usr)->pluck('key')->all())->toBe(['reauth_ttl_minutes', 'idle_minutes', 'idle_minutes_medical', 'offline_pin_lock_minutes']);
    $this->putJson('/api/v1/company-settings/reauth_ttl_minutes', ['value' => 500], $h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/reauth_ttl_minutes', ['value' => 30], $h)->assertOk()->assertJsonPath('data.value', 30);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    app()->instance(CompanyContext::class, new CompanyContext(HUAYLAS_ID, '', 'company_admin', 'Huaylas', '20000000000'));
    try {
        expect(MedicalAccess::ttl())->toBe(30)
            ->and(LegalParams::number('signature_request_ttl_days', 0))->toEqual(5);
    } finally {
        app()->forgetInstance(CompanyContext::class);
    }
});
