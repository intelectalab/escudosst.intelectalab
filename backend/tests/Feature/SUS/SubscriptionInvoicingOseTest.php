<?php

// Puntos 4, 5 y 6 (M-SUS RN-SUS-06 / SCR-SUS-04): facturación electrónica de suscripciones vía ElectronicInvoiceProvider
// (Manual por defecto / apagado; Nubefact OSE cuando el dueño lo activa en Proveedores y claves) con estados SUNAT
// (pendiente → aceptada/rechazada → anulada) y paso a paso de configuración en Proveedores.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->update("update platform_providers set provider = null, mode = 'test', settings = '{}'::jsonb, secret_enc = null where code = 'einvoice'");
});

afterEach(function () {
    DB::connection('platform')->update("update platform_providers set provider = null, mode = 'test', settings = '{}'::jsonb, secret_enc = null where code = 'einvoice'");
});

it('mantiene las facturas de suscripción en modo manual por defecto y emite/consulta/anula en OSE al activarlo', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));

    // Proveedores y claves expone las guías paso a paso y deja OSE apagado por defecto.
    $provs = $this->getJson('/api/v1/internal/providers', $h)->assertOk()->json('data');
    $einvoice = collect($provs)->firstWhere('code', 'einvoice');
    expect($einvoice['live'])->toBeFalse()
        ->and($einvoice['pending'])->toBeFalse()
        ->and($einvoice['setup_steps'])->not->toBeEmpty();

    $ms = collect($provs)->firstWhere('code', 'microsoft');
    expect($ms)->not->toBeNull()
        ->and($ms['live'])->toBeFalse()
        ->and($ms['setup_steps'])->not->toBeEmpty();

    // Crear un pago de suscripción con OSE apagado → queda pendiente (manual), sin llamadas HTTP.
    $sub = DB::connection('platform')->selectOne('select id, account_id from subscriptions where company_id = ? limit 1', [HUAYLAS_ID]);
    $httpCalls = 0;
    Http::fake([
        'https://api.nubefact.com/api/v1/test-demo' => Http::sequence()
            ->push(['aceptada_por_sunat' => false, 'sunat_responsecode' => '2100', 'sunat_description' => 'Error de prueba'], 200)
            ->push(['aceptada_por_sunat' => true, 'sunat_responsecode' => '0', 'sunat_description' => 'Aceptada', 'enlace' => 'https://nubefact.com/pdf/F001-1', 'codigo_hash' => 'HASH-ABC'], 200)
            ->push(['aceptada_por_sunat' => true, 'sunat_responsecode' => '0', 'enlace' => 'https://nubefact.com/pdf/F001-1'], 200)
            ->push(['anulado' => true, 'sunat_responsecode' => '0', 'sunat_description' => 'Baja comunicada'], 200),
    ]);
    $this->postJson("/api/v1/internal/subscriptions/{$sub->id}/payments", [
        'amount' => 350.00,
        'method' => 'transfer',
        'reference' => 'OP-SUS-100',
        'paid_at' => '2026-12-20',
        'periods' => 1,
        'period_months' => 1,
    ], $h)->assertCreated();
    Http::assertNothingSent();

    $billing = $this->getJson('/api/v1/internal/billing', $h)->assertOk();
    expect($billing->json('data.einvoice_live'))->toBeFalse();
    $invId = collect($billing->json('data.payments'))->firstWhere('reference', 'OP-SUS-100')['invoice_id'];
    expect($invId)->not->toBeNull();

    // Con OSE apagado, intentar emitir devuelve 409 explicando que está en modo manual.
    $this->postJson("/api/v1/internal/billing/invoices/{$invId}/emit", [], $h)->assertStatus(409);

    // Activar Nubefact en Proveedores y claves.
    $this->putJson('/api/v1/internal/providers/einvoice', [
        'provider' => 'nubefact',
        'mode' => 'live',
        'settings' => [
            'ruc' => '20100070970',
            'series_invoice' => 'F001',
            'series_receipt' => 'B001',
            'api_url' => 'https://api.nubefact.com/api/v1/test-demo',
        ],
        'secrets' => ['token' => 'tok-demo-123456'],
    ], $h)->assertOk()->assertJsonPath('data.live', true);

    // Emitir factura → Nubefact la rechaza primero (código 2100 → rejected), luego al reintentar la acepta (accepted).
    $this->postJson("/api/v1/internal/billing/invoices/{$invId}/emit", [], $h)
        ->assertOk()
        ->assertJsonPath('data.sunat_status', 'rejected')
        ->assertJsonPath('data.series', 'F001');

    // Reintentar emisión → aceptada por SUNAT con IGV desglosado (subtotal + tax = total).
    $ok = $this->postJson("/api/v1/internal/billing/invoices/{$invId}/emit", [], $h)
        ->assertOk()
        ->assertJsonPath('data.sunat_status', 'accepted')
        ->assertJsonPath('data.pdf_file_key', 'https://nubefact.com/pdf/F001-1');
    expect((float) $ok->json('data.subtotal') + (float) $ok->json('data.tax'))->toBe(350.0);

    // Consultar estado en SUNAT.
    $this->postJson("/api/v1/internal/billing/invoices/{$invId}/sync", [], $h)
        ->assertOk()
        ->assertJsonPath('data.sunat_status', 'accepted');

    // Anular comprobante ante OSE → status = voided.
    $this->postJson("/api/v1/internal/billing/invoices/{$invId}/void", ['reason' => 'Error en razón social'], $h)
        ->assertOk()
        ->assertJsonPath('data.status', 'voided');

    // Limpiar el pago/factura creados fuera de transacción (conexión pgsql_owner).
    DB::connection('pgsql_owner')->delete('delete from payments where invoice_id = ?', [$invId]);
    DB::connection('pgsql_owner')->delete('delete from invoices where id = ?', [$invId]);
});
