<?php

// M-VTA pasarela de pagos y comprobantes de la empresa vendedora: contratos PaymentGateway y ElectronicInvoiceProvider,
// simulador «fake» (DA-24), llaves como referencia (RN-VTA-04), webhook firmado e idempotente (RN-VTA-06/07), confirmación solo
// por webhook o consulta (RN-VTA-08), conciliación (RN-VTA-09), comprobante al pagar y nota de crédito al reembolsar con la
// implementación manual (RN-VTA-17), reintentos, avisos (pago rechazado, firma inválida reiterada, comprobante rechazado)
// y reportes de conciliación y reembolsos (SCR-VTA-10, 11, 16, 17 y 20).

use App\Core\Auth\Permissions;
use App\Core\Support\Soles;
use App\Core\Tenancy\DbContext;
use App\Modules\AUL\Invoicing\ElectronicInvoiceProvider;
use App\Modules\AUL\Invoicing\InvoiceResult;
use App\Modules\AUL\LearnerMail;
use App\Modules\AUL\Payments\FakeGateway;
use App\Modules\AUL\Payments\GatewayResult;
use App\Modules\AUL\Payments\Gateways;
use App\Modules\AUL\Payments\PaymentGateway;
use App\Modules\AUL\Payments\WebhookEvent;
use App\Modules\AUL\VtaSales;
use Brick\Money\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Proveedor de comprobantes solo para pruebas: falla el primer envío (error de red) y luego acepta. */
final class GiTestOse implements ElectronicInvoiceProvider
{
    public static int $calls = 0;

    public function automatic(): bool
    {
        return true;
    }

    public function issueReceipt(object $document, array $issuer): InvoiceResult
    {
        if (self::$calls++ === 0) {
            throw new RuntimeException('Tiempo de espera agotado');
        }

        return new InvoiceResult('accepted', 'OSE-'.$document->number, '0', 'Aceptada', 'hash123');
    }

    public function issueInvoice(object $document, array $issuer): InvoiceResult
    {
        return new InvoiceResult('rejected', 'OSE-F'.$document->number, '2800', 'RUC del receptor no válido');
    }

    public function issueCreditNote(object $document, object $related, array $issuer): InvoiceResult
    {
        return new InvoiceResult('sent', 'OSE-NC'.$document->number);
    }

    public function status(object $document, array $issuer): InvoiceResult
    {
        return new InvoiceResult('accepted');
    }

    public function voidInvoice(object $document, string $reason, array $issuer): InvoiceResult
    {
        return new InvoiceResult('voided', 'OSE-VOID-'.$document->number, '0', $reason);
    }

    public function download(object $document, array $issuer, string $kind): ?array
    {
        return ['content' => $kind === 'pdf' ? "%PDF-1.4\n%prueba" : '<?xml version="1.0"?><x/>', 'mime' => $kind === 'pdf' ? 'application/pdf' : 'application/xml',
            'name' => "{$document->series}-{$document->number}.".($kind === 'pdf' ? 'pdf' : 'xml')];
    }
}

/** Pasarela solo para pruebas (otra «marca»): muestra que el módulo no cambia al enchufar otra implementación del contrato. */
final class GiTestGateway implements PaymentGateway
{
    public function checkout(object $gateway, object $order): array
    {
        return ['public_key' => $gateway->public_key];
    }

    public function createCharge(object $gateway, array $secrets, array $charge): GatewayResult
    {
        return new GatewayResult('ch_'.md5($charge['idempotency_key']), 'pending', $charge['amount'], orderRef: $charge['order_id']);
    }

    public function getCharge(object $gateway, array $secrets, string $chargeId): GatewayResult
    {
        return new GatewayResult($chargeId, 'pending', Soles::zero());
    }

    public function refund(object $gateway, array $secrets, string $chargeId, Money $amount, string $idempotencyKey, string $reason): GatewayResult
    {
        return new GatewayResult('rf_1', 'failed', $amount, 'refund', message: 'Fondos insuficientes');
    }

    public function verifyWebhook(object $gateway, string $webhookSecret, string $rawBody, array $headers): bool
    {
        return hash_equals(hash_hmac('sha256', $rawBody, $webhookSecret), (string) ($headers['x-test-sign'][0] ?? ''));
    }

    public function parseWebhook(string $rawBody, array $headers): WebhookEvent
    {
        $e = json_decode($rawBody, true);

        return new WebhookEvent($e['id'], new GatewayResult($e['charge'], $e['status'], Soles::of($e['amount']), orderRef: $e['order'],
            raw: ['card_number' => '4111111111111111', 'cvv' => '123', 'brand' => 'visa']));
    }

    public function test(object $gateway, array $secrets): array
    {
        return [true, 'ok'];
    }
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Mail::fake();
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source, company_enabled from feature_flags where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled', company_enabled = true where company_id = ? and module_code in ('VTA', 'AUL')", [HUAYLAS_ID]);
    Permissions::flush();
    GiTestOse::$calls = 0;
    DB::transaction(function () {
        DbContext::setCompany(HUAYLAS_ID);
        $course = DB::selectOne("insert into courses (company_id, code, title, hours, status, published_at) values (?, ?, 'Primeros auxilios', 4, 'published', now()) returning id",
            [HUAYLAS_ID, 'GI-'.random_int(1000, 9999)])->id;
        $this->slug = 'pa-'.random_int(10000, 99999);
        $this->offer = DB::selectOne("insert into course_offers (company_id, course_id, slug, title, list_price, price_includes_igv, igv_affectation, is_public, status, allows_company_purchase)
                                      values (?, ?, ?, 'Primeros auxilios', 118, true, 'taxed', true, 'published', true) returning id", [HUAYLAS_ID, $course, $this->slug])->id;
        DbContext::setCompany(null);
    });
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ?, company_enabled = ? where id = ?', [$f->mode, $f->source, $f->company_enabled ? 'true' : 'false', $f->id]);
    }
    app('auth')->forgetGuards();
    Permissions::flush();
});

function giQuery(string $sql, array $b = []): array
{
    return DB::transaction(function () use ($sql, $b) {
        DbContext::setCompany(HUAYLAS_ID);
        $r = DB::select($sql, $b);
        DbContext::setCompany(null);

        return $r;
    });
}

function giIn(callable $fn): mixed
{
    return DB::transaction(function () use ($fn) {
        DbContext::setCompany(HUAYLAS_ID);
        $r = VtaSales::asCompany(HUAYLAS_ID, $fn);
        DbContext::setCompany(null);

        return $r;
    });
}

/** Pedido desde el catálogo público: devuelve [número, clave]. */
function giOrder($t, array $extra = []): array
{
    $key = (string) Str::uuid();
    $o = $t->postJson('/api/v1/public/courses/'.HUAYLAS_ID.'/'.$t->slug.'/order', array_merge(['buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => '70'.random_int(100000, 999999),
        'first_name' => 'Rosa', 'last_name' => 'Huamán', 'email' => 'rosa.gi@example.com', 'privacy_consent' => true, 'terms_accepted' => true, 'idempotency_key' => $key], $extra))->assertCreated()->json('data');

    return [$o['order_number'], $key];
}

function giSeries($t): void
{
    foreach ([['receipt', null, 'B001'], ['invoice', null, 'F001'], ['credit_note', 'receipt', 'BC01'], ['credit_note', 'invoice', 'FC01']] as [$type, $for, $s]) {
        $t->postJson('/api/v1/vta/einvoice/series', ['document_type' => $type, 'for_document_type' => $for, 'series' => $s], $t->h)->assertOk();
    }
}

function giFake($t): object
{
    $t->putJson('/api/v1/vta/gateway', ['provider' => 'fake', 'mode' => 'test', 'allowed_methods' => ['card', 'yape'], 'is_active' => true], $t->h)->assertOk();

    return giQuery("select * from payment_gateways where provider = 'fake'")[0];
}

it('guarda las llaves como referencia cifrada, no activa una pasarela no integrada y el simulador solo funciona en pruebas (SCR-VTA-10, RN-VTA-04)', function () {
    $g = $this->getJson('/api/v1/vta/gateway', $this->h)->assertOk()->json('data');
    expect($g['online_available'])->toBeFalse()->and($g['notice'])->toContain('no está disponible');
    expect(collect($g['providers'])->firstWhere('code', 'culqi')['integrated'])->toBeFalse();

    $this->putJson('/api/v1/vta/gateway', ['provider' => 'culqi', 'mode' => 'test', 'secret_key' => 'sk_test_SECRETO1234', 'webhook_secret' => 'whsec_9876', 'is_active' => true], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('is_active');
    $saved = $this->putJson('/api/v1/vta/gateway', ['provider' => 'culqi', 'mode' => 'test', 'public_key' => 'pk_test_1', 'secret_key' => 'sk_test_SECRETO1234', 'webhook_secret' => 'whsec_9876'], $this->h)
        ->assertOk()->json('data.gateways.0');
    expect($saved['secret_key_set'])->toBe('••••1234')->and($saved['is_active'])->toBeFalse()->and($saved['webhook_url'])->toContain('/api/v1/webhooks/payments/'.$saved['id']);
    $row = giQuery('select secret_key_ref, webhook_secret_ref, secrets_enc from payment_gateways where id = ?', [$saved['id']])[0];
    expect($row->secret_key_ref)->toStartWith('app-encrypted://')->and($row->secrets_enc)->not->toContain('SECRETO1234')
        ->and(json_encode(giQuery("select changes from audit_logs where entity_type = 'payment_gateways' and entity_id = ?", [$saved['id']])))->not->toContain('SECRETO1234');
    $this->postJson('/api/v1/vta/gateway/test', ['id' => $saved['id']], $this->h)->assertOk()->assertJsonPath('data.ok', null);

    $this->putJson('/api/v1/vta/gateway', ['provider' => 'fake', 'mode' => 'production', 'is_active' => true], $this->h)->assertStatus(422)->assertJsonValidationErrors('mode');
    $fake = giFake($this);
    $this->postJson('/api/v1/vta/gateway/test', ['id' => $fake->id], $this->h)->assertOk()->assertJsonPath('data.ok', true);
    $this->getJson('/api/v1/vta/gateway', $this->h)->assertJsonPath('data.online_available', true);
    $this->getJson('/api/v1/public/courses/'.HUAYLAS_ID.'/'.$this->slug)->assertOk()->assertJsonPath('data.online_payment.label', FakeGateway::LABEL);
});

it('sin pasarela el pago en línea no está disponible y el resultado espera el pago manual (SCR-VTA-16/17)', function () {
    [$n, $k] = giOrder($this);
    $this->getJson('/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}?key={$k}")->assertOk()
        ->assertJsonPath('data.state', 'awaiting_payment')->assertJsonPath('data.online_payment.available', false);
    $this->postJson('/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}/pay", ['key' => $k, 'token' => 'tok_fake_paid'])->assertStatus(409);
    $this->getJson('/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}?key=otra")->assertNotFound();
});

it('confirma solo por webhook firmado, rechaza firmas inválidas y aplica el mismo evento una sola vez (RN-VTA-06/07/08, criterios 2 a 5)', function () {
    giSeries($this);
    $g = giFake($this);
    [$n, $k] = giOrder($this);
    $base = '/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}";
    expect($this->getJson("{$base}?key={$k}")->json('data.online_payment.checkout.tokens'))->toHaveCount(3);
    $this->postJson("{$base}/pay", ['key' => $k, 'token' => 'tok_fake_pending'])->assertOk()->assertJsonPath('data.state', 'pending_confirmation');
    // Volver a enviar el formulario no crea otro cargo (RN-VTA-08).
    $this->postJson("{$base}/pay", ['key' => $k, 'token' => 'tok_fake_paid'])->assertOk()->assertJsonPath('data.charge_status', 'pending');
    $this->getJson("{$base}?key={$k}")->assertJsonPath('data.state', 'pending_confirmation')->assertJsonPath('data.can_simulate', true);
    $order = giQuery('select id, status from orders where order_number = ?', [$n])[0];
    expect($order->status)->toBe('pending_payment')->and(giQuery('select count(*) as n from course_enrollments e join order_items i on i.id = e.order_item_id where i.order_id = ?', [$order->id])[0]->n)->toBe(0);

    // Firma inválida: 401, queda en la bitácora y el pedido no cambia.
    $charge = giQuery("select provider_reference from payment_transactions where order_id = ? and kind = 'charge' limit 1", [$order->id])[0]->provider_reference;
    $body = json_encode(['id' => 'evt_gi_1', 'type' => 'charge.succeeded', 'data' => ['charge_id' => $charge, 'status' => 'succeeded', 'amount' => 118, 'order_id' => $order->id, 'kind' => 'charge']]);
    $this->call('POST', "/api/v1/webhooks/payments/{$g->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => 'firma-falsa'], $body)->assertStatus(401);
    expect(giQuery('select status from orders where id = ?', [$order->id])[0]->status)->toBe('pending_payment')
        ->and(giQuery("select count(*) as n from audit_logs where action = 'webhook_invalid_signature' and entity_id = ?", [$g->id])[0]->n)->toBe(1);

    // Firma válida, tres veces el mismo evento: una sola matrícula, un solo comprobante y una sola confirmación exitosa.
    $secret = giIn(fn () => Gateways::secrets(DB::selectOne('select * from payment_gateways where id = ?', [$g->id]))['webhook_secret']);
    $sig = FakeGateway::sign($body, $secret);
    $results = [];
    foreach (range(1, 3) as $i) {
        $results[] = $this->call('POST', "/api/v1/webhooks/payments/{$g->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $sig], $body)->assertOk()->json('result');
    }
    expect($results)->toBe(['applied', 'duplicate', 'duplicate']);
    $r = giQuery("select o.status, o.paid_at,
                         (select count(*) from course_enrollments e join order_items i on i.id = e.order_item_id where i.order_id = o.id) as enr,
                         (select count(*) from sales_documents d where d.order_id = o.id) as docs,
                         (select count(*) from payment_transactions t where t.order_id = o.id and t.status = 'succeeded' and t.source <> 'api_response') as ok,
                         (select invalid_signature_count from payment_gateways where id = ?) as invalid
                    from orders o where o.id = ?", [$g->id, $order->id])[0];
    // M-VTA §9: pagado y con su matrícula creada → fulfilled (entregado).
    expect($r->status)->toBe('fulfilled')->and($r->enr)->toBe(1)->and($r->docs)->toBe(1)->and($r->ok)->toBe(1)->and($r->invalid)->toBe(0);
    $this->getJson("{$base}?key={$k}")->assertJsonPath('data.state', 'paid');
    // Boleta con la serie B de la empresa vendedora, pendiente de cargar a mano (implementación manual).
    $doc = giQuery('select document_type, series, number, provider, status from sales_documents where order_id = ?', [$order->id])[0];
    expect([$doc->document_type, $doc->series, $doc->number, $doc->provider, $doc->status])->toBe(['receipt', 'B001', 1, 'manual', 'pending']);
    // RN-VTA-03: ninguna carga útil guardada lleva datos de tarjeta.
    expect(giQuery("select count(*) as n from payment_transactions where order_id = ? and payload::text ~* '(card_number|cvv|4111)'", [$order->id])[0]->n)->toBe(0);
});

it('un pago rechazado avisa al comprador y se puede reintentar con un nuevo intento (SCR-VTA-17, §10 «Pago rechazado»)', function () {
    giFake($this);
    [$n, $k] = giOrder($this);
    $base = '/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}";
    $this->postJson("{$base}/pay", ['key' => $k, 'token' => 'tok_fake_rejected'])->assertOk();
    // El navegador no confirma: el rechazo llega al consultar a la pasarela.
    $this->getJson("{$base}?key={$k}")->assertJsonPath('data.state', 'rejected');
    Mail::assertSent(LearnerMail::class, fn ($m) => $m->hasTo('rosa.gi@example.com') && $m->title === 'Tu pago no se completó');
    $this->postJson("{$base}/pay", ['key' => $k, 'token' => 'tok_fake_paid'])->assertOk();
    $this->getJson("{$base}?key={$k}")->assertJsonPath('data.state', 'paid');
    $keys = giQuery("select distinct t.idempotency_key from payment_transactions t join orders o on o.id = t.order_id where o.order_number = ? and t.kind = 'charge'", [$n]);
    expect($keys)->toHaveCount(2);
});

it('el pago pendiente se confirma con el aviso del simulador y la conciliación consulta los pedidos sin webhook (RN-VTA-09)', function () {
    $g = giFake($this);
    [$n, $k] = giOrder($this);
    $base = '/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}";
    $this->postJson("{$base}/pay", ['key' => $k, 'token' => 'tok_fake_pending'])->assertOk();
    $this->postJson("{$base}/simulate", ['key' => $k, 'status' => 'succeeded'])->assertOk()->assertJsonPath('data.state', 'paid');

    // Conciliación: un cargo antiguo sin webhook, ya aprobado en la pasarela.
    [$n2] = giOrder($this, ['email' => 'otro.gi@example.com']);
    $done = giIn(function () use ($g, $n2) {
        $o = DB::selectOne('select * from orders where order_number = ?', [$n2]);
        $gw = DB::selectOne('select * from payment_gateways where id = ?', [$g->id]);
        $r = (new FakeGateway)->createCharge($gw, [], ['amount' => Soles::of('118.00'), 'token' => 'tok_fake_paid', 'idempotency_key' => $o->id.':1', 'order_id' => $o->id]);
        DB::update('update orders set payment_gateway_id = ? where id = ?', [$g->id, $o->id]);
        DB::insert("insert into payment_transactions (company_id, order_id, payment_gateway_id, provider, external_id, provider_reference, kind, status, amount, idempotency_key, payload_sha256, source, received_at)
                    values (?, ?, ?, 'fake', ?, ?, 'charge', 'pending', 118, ?, decode(md5('x'), 'hex'), 'api_response', now() - interval '2 hours')", [HUAYLAS_ID, $o->id, $g->id, $r->id.':created', $r->id, $o->id.':1']);

        return Gateways::reconcile();
    });
    expect($done)->toBe(1)->and(giQuery('select status from orders where order_number = ?', [$n2])[0]->status)->toBe('fulfilled');
});

it('reembolsa en la pasarela, emite la nota de crédito ligada y lo muestra en conciliación y reembolsos (RN-VTA-17/18, SCR-VTA-07/20)', function () {
    giSeries($this);
    giFake($this);
    [$n, $k] = giOrder($this);
    $base = '/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}";
    $this->postJson("{$base}/pay", ['key' => $k, 'token' => 'tok_fake_paid'])->assertOk();
    $this->getJson("{$base}?key={$k}")->assertJsonPath('data.state', 'paid');
    $id = giQuery('select id from orders where order_number = ?', [$n])[0]->id;
    $r = $this->postJson("/api/v1/vta/orders/{$id}/refund", ['amount' => 118, 'reason' => 'Se retiró del curso'], $this->h)->assertOk()->json('data');
    expect($r['gateway'])->toBe('refunded')->and($r['credit_note']['number'])->toBe('BC01-1');
    $cn = giQuery("select d.related_document_id, r.series, d.total, d.taxable_amount, d.igv_amount from sales_documents d join sales_documents r on r.id = d.related_document_id
                    where d.order_id = ? and d.document_type = 'credit_note'", [$id])[0];
    expect($cn->series)->toBe('B001')->and((float) $cn->total)->toBe(118.0)->and((float) $cn->taxable_amount)->toBe(100.0)->and((float) $cn->igv_amount)->toBe(18.0);
    expect(giQuery("select count(*) as n from payment_transactions where order_id = ? and kind = 'refund' and status = 'succeeded'", [$id])[0]->n)->toBe(1);
    // M-VTA §9: el cobro pasa de succeeded a refunded por su transacción de reembolso; el pedido queda refunded.
    expect(giQuery("select count(*) as n from payment_transactions where order_id = ? and kind = 'charge' and status = 'refunded'", [$id])[0]->n)->toBe(1)
        ->and(giQuery('select status from orders where id = ?', [$id])[0]->status)->toBe('refunded');

    foreach (['reconciliation', 'refunds'] as $rep) {
        $x = $this->get("/api/v1/vta/{$rep}.xlsx", $this->h)->assertOk();
        expect($x->headers->get('Content-Type'))->toContain('spreadsheetml');
    }
});

it('una pasarela distinta entra por el mismo contrato: limpia datos de tarjeta y un reembolso rechazado no cambia el pedido', function () {
    config(['vta.payment_drivers.culqi' => GiTestGateway::class]);
    $this->putJson('/api/v1/vta/gateway', ['provider' => 'culqi', 'mode' => 'test', 'public_key' => 'pk', 'secret_key' => 'sk_x', 'webhook_secret' => 'wh_secret', 'is_active' => true], $this->h)->assertOk();
    $g = giQuery("select * from payment_gateways where provider = 'culqi'")[0];
    [$n, $k] = giOrder($this);
    $this->postJson('/api/v1/public/courses/'.HUAYLAS_ID."/orders/{$n}/pay", ['key' => $k, 'token' => 'tkn_123'])->assertOk();
    $o = giQuery('select id from orders where order_number = ?', [$n])[0];
    $body = json_encode(['id' => 'ev1', 'charge' => 'ch_'.md5($o->id.':1'), 'status' => 'succeeded', 'amount' => 118, 'order' => $o->id]);
    $this->call('POST', "/api/v1/webhooks/payments/{$g->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TEST_SIGN' => hash_hmac('sha256', $body, 'wh_secret')], $body)
        ->assertOk()->assertJsonPath('result', 'applied');
    expect(giQuery("select count(*) as n from payment_transactions where order_id = ? and payload::text ~* '(card_number|cvv|4111)'", [$o->id])[0]->n)->toBe(0);
    $this->postJson("/api/v1/vta/orders/{$o->id}/refund", ['amount' => 50, 'reason' => 'Prueba de rechazo'], $this->h)->assertStatus(409);
    expect((float) giQuery('select refunded_total from orders where id = ?', [$o->id])[0]->refunded_total)->toBe(0.0);
});

it('avisa al administrador de cuenta cuando las firmas inválidas superan el umbral (§10)', function () {
    $g = giFake($this);
    // Administrador de cuenta de la empresa (destinatario del aviso, M-VTA §10).
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
    giQuery("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, (select id from roles where account_id is null and code = 'account_admin'), 'active', now()) returning id", [HUAYLAS_ID, $admin]);
    $limit = (int) DB::connection('platform')->selectOne("select value from legal_parameters where key = 'webhook_invalid_signature_threshold' and company_id is null")->value;
    foreach (range(1, $limit + 1) as $i) {
        $this->call('POST', "/api/v1/webhooks/payments/{$g->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => 'x'], '{"id":"e'.$i.'"}')->assertStatus(401);
    }
    expect(giQuery("select count(*) as n from notifications where event_code = 'vta.webhook_invalid_signature' and subject_id = ? and recipient_user_id = ?", [$g->id, $admin])[0]->n)->toBe(1);
    $this->call('POST', '/api/v1/webhooks/payments/'.Str::uuid(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();
});

it('implementación manual: el pago manual deja la factura pendiente, se carga con serie, número y archivos y su rechazo avisa (ESCU-353)', function () {
    $o = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20545454541',
        'legal_name' => 'Constructora Sur SAC', 'ruc' => '20545454541', 'email' => 'compras.gi@example.com', 'seats' => 2], $this->h)->assertCreated()->json('data');
    // Sin series configuradas: el pago sigue y se indica qué falta.
    $paid = $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'transfer', 'reference' => 'GI-0001', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk()->json('data');
    expect($paid['document'])->toBeNull()->and($paid['document_note'])->toContain('serie de facturas');
    expect(collect($this->getJson('/api/v1/vta/einvoice', $this->h)->json('data.orders_without_document'))->pluck('id'))->toContain($o['id']);

    $this->postJson('/api/v1/vta/einvoice/series', ['document_type' => 'invoice', 'series' => 'B002'], $this->h)->assertStatus(422)->assertJsonValidationErrors('series');
    giSeries($this);
    $doc = $this->postJson("/api/v1/vta/orders/{$o['id']}/sales-document", [], $this->h)->assertCreated()->json('data');
    expect([$doc['type_label'], $doc['series'], $doc['number'], $doc['status']])->toBe(['Factura', 'F001', 1, 'pending']);
    $issuer = $this->getJson('/api/v1/vta/einvoice', $this->h)->json('data');
    expect($issuer['issuer']['ruc'])->toBe(trim(giQuery('select ruc from companies where id = ?', [HUAYLAS_ID])[0]->ruc))->and($issuer['notice'])->toContain('contador');

    // Se emitió fuera con otro número: se registra, se suben PDF, XML y CDR y se descarga.
    $this->postJson('/api/v1/vta/sales-documents/manual', ['document_id' => $doc['id'], 'series' => 'F001', 'number' => 57, 'issue_date' => date('Y-m-d'), 'status' => 'accepted'], $this->h)
        ->assertCreated()->assertJsonPath('data.status_label', 'Aceptado');
    $dir = sys_get_temp_dir();
    file_put_contents("{$dir}/gi.pdf", "%PDF-1.4\n%fin");
    file_put_contents("{$dir}/gi.xml", '<?xml version="1.0"?><Invoice/>');
    $this->post("/api/v1/vta/sales-documents/{$doc['id']}/files", ['kind' => 'pdf', 'file' => new UploadedFile("{$dir}/gi.pdf", 'F001-57.pdf', 'application/pdf', null, true)], $this->h)->assertCreated();
    $this->post("/api/v1/vta/sales-documents/{$doc['id']}/files", ['kind' => 'xml', 'file' => new UploadedFile("{$dir}/gi.xml", 'F001-57.xml', 'application/xml', null, true)], $this->h)->assertCreated();
    $this->post("/api/v1/vta/sales-documents/{$doc['id']}/files", ['kind' => 'cdr', 'file' => new UploadedFile("{$dir}/gi.pdf", 'R.pdf', 'application/pdf', null, true)], $this->h)->assertStatus(422);
    $this->post("/api/v1/vta/sales-documents/{$doc['id']}/files", ['kind' => 'cdr', 'file' => new UploadedFile("{$dir}/gi.xml", 'R-F001-57.xml', 'application/xml', null, true)], $this->h)
        ->assertCreated()->assertJsonPath('data.has_cdr', true);
    expect($this->getJson("/api/v1/vta/sales-documents/{$doc['id']}/download/pdf", $this->h)->assertOk()->json('data.file_id'))->not->toBeNull();

    // Nota de crédito de un reembolso parcial y su registro como rechazada: aviso al administrador de ventas.
    $r = $this->postJson("/api/v1/vta/orders/{$o['id']}/refund", ['amount' => 59, 'reason' => 'Se redujo la cantidad', 'seats' => 1], $this->h)->assertOk()->json('data');
    expect($r['gateway'])->toBe('manual')->and($r['credit_note']['number'])->toBe('FC01-1');
    $this->postJson('/api/v1/vta/sales-documents/manual', ['document_id' => $r['credit_note']['id'], 'series' => 'FC01', 'number' => 3, 'issue_date' => date('Y-m-d'),
        'status' => 'rejected', 'sunat_description' => 'Fecha fuera de plazo'], $this->h)->assertCreated();
    expect(giQuery("select count(*) as n from notifications where event_code = 'vta.document_rejected' and subject_id = ?", [$r['credit_note']['id']])[0]->n)->toBeGreaterThan(0);
});

it('un proveedor automático reintenta ante un error de envío, guarda sus archivos y un rechazo avisa (contrato ElectronicInvoiceProvider)', function () {
    config(['vta.einvoice_drivers.giose' => GiTestOse::class]);
    $this->postJson('/api/v1/vta/einvoice/series', ['document_type' => 'receipt', 'series' => 'B010', 'provider' => 'giose'], $this->h)->assertOk();
    $this->postJson('/api/v1/vta/einvoice/series', ['document_type' => 'invoice', 'series' => 'F010', 'provider' => 'giose'], $this->h)->assertOk();
    $o = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'person', 'document_type' => 'DNI', 'document_number' => '74747474',
        'first_name' => 'Iván', 'last_name' => 'Soto', 'email' => 'ivan.gi@example.com'], $this->h)->assertCreated()->json('data');
    $d = $this->postJson("/api/v1/vta/orders/{$o['id']}/pay", ['method' => 'yape', 'reference' => 'GI-0002', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk()->json('data.document');
    $row = giQuery('select status, retry_count, last_error, next_retry_at from sales_documents where id = ?', [$d['id']])[0];
    expect($row->status)->toBe('pending')->and($row->retry_count)->toBe(1)->and($row->last_error)->toContain('Tiempo de espera')->and($row->next_retry_at)->not->toBeNull();

    $this->postJson("/api/v1/vta/sales-documents/{$d['id']}/retry", [], $this->h)->assertOk()->assertJsonPath('data.status', 'accepted')
        ->assertJsonPath('data.has_pdf', true)->assertJsonPath('data.has_xml', true);
    $this->postJson("/api/v1/vta/sales-documents/{$d['id']}/retry", [], $this->h)->assertStatus(409);
    // Un estado anterior no retrocede.
    $this->postJson("/api/v1/vta/sales-documents/{$d['id']}/status", [], $this->h)->assertOk()->assertJsonPath('data.status', 'accepted');

    $c = $this->postJson('/api/v1/vta/sell', ['course_offer_id' => $this->offer, 'buyer_type' => 'company', 'document_type' => 'RUC', 'document_number' => '20545454541',
        'legal_name' => 'Constructora Sur SAC', 'ruc' => '20545454541', 'email' => 'compras2.gi@example.com', 'seats' => 1], $this->h)->assertCreated()->json('data');
    $f = $this->postJson("/api/v1/vta/orders/{$c['id']}/pay", ['method' => 'transfer', 'reference' => 'GI-0003', 'evidence_file_id' => evidenceFile($this->h, 'VTA')], $this->h)->assertOk()->json('data.document');
    expect($f['status'])->toBe('rejected')
        ->and(giQuery("select count(*) as n from notifications where event_code = 'vta.document_rejected' and subject_id = ?", [$f['id']])[0]->n)->toBeGreaterThan(0);
});
