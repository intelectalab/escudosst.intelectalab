<?php

namespace App\Modules\AUL\Payments;

use App\Core\Support\Soles;
use Brick\Money\Money;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pasarela Culqi (API v2, docs/09 §12) para la venta de cursos: cada empresa usa su cuenta (llave pública, llave secreta y
 * usuario:clave del webhook, guardados en payment_gateways; los secretos cifrados).
 *
 * Preparada pero apagada: solo se ofrece cuando el servidor tiene VTA_CULQI_ENABLED=1 (config/vta.php). Hasta entonces el
 * cobro sigue con el pago manual (número de operación). Antes de habilitarla: probar con las llaves de integración
 * (pk_test / sk_test) y agregar el formulario Culqi Checkout en el navegador (y su dominio a la CSP).
 *
 *  - El navegador tokeniza la tarjeta con Culqi Checkout: aquí llega solo el token (tkn_… o ype_… de Yape).
 *  - Montos en céntimos. El pedido se da por pagado solo por webhook verificado o por consulta del cargo.
 *  - Webhook: Culqi no firma el cuerpo; se configura con usuario y clave (autenticación básica) en Culqi › Eventos ›
 *    Webhooks, y aquí se exige ese «usuario:clave» (el secreto del webhook de la pasarela).
 */
final class CulqiGateway implements PaymentGateway
{
    public const API = 'https://api.culqi.com/v2';

    public function checkout(object $gateway, object $order): array
    {
        return ['provider' => 'culqi', 'public_key' => $gateway->public_key, 'amount' => Soles::cents(Soles::of($order->total)), 'currency' => 'PEN',
            'title' => mb_substr((string) ($order->order_number ?? 'Pedido'), 0, 80), 'script' => 'https://checkout.culqi.com/js/v4'];
    }

    public function createCharge(object $gateway, array $secrets, array $charge): GatewayResult
    {
        $res = $this->http($secrets)->withHeaders(['Idempotency-Key' => $charge['idempotency_key']])->post(self::API.'/charges', [
            'amount' => Soles::cents($charge['amount']),
            'currency_code' => $charge['currency'] ?: 'PEN',
            'email' => $charge['email'],
            'source_id' => $charge['token'],
            'description' => mb_substr($charge['description'], 0, 80),
            'metadata' => ['order_id' => $charge['order_id'], 'order_number' => $charge['order_number']],
        ]);
        $j = $res->json() ?: [];
        if ($res->status() >= 500 || $res->status() === 401) {
            throw new RuntimeException('Culqi: '.($j['merchant_message'] ?? $res->status()));
        }
        if (($j['object'] ?? '') === 'error') {
            return new GatewayResult((string) ($j['charge_id'] ?? 'err_'.substr(hash('sha256', $charge['idempotency_key']), 0, 16)), 'failed', $charge['amount'],
                orderRef: $charge['order_id'], message: (string) ($j['user_message'] ?? 'El pago fue rechazado.'), raw: $this->clean($j));
        }
        // 3-D Secure u otra revisión: queda pendiente hasta el webhook o la consulta.
        if (isset($j['action_code']) && ($j['object'] ?? '') !== 'charge') {
            return new GatewayResult('pending_'.substr(hash('sha256', $charge['idempotency_key']), 0, 16), 'pending', $charge['amount'],
                orderRef: $charge['order_id'], message: (string) ($j['user_message'] ?? 'Falta confirmar el pago.'), raw: $this->clean($j));
        }

        return $this->fromCharge($j);
    }

    public function getCharge(object $gateway, array $secrets, string $chargeId): GatewayResult
    {
        $res = $this->http($secrets)->get(self::API.'/charges/'.rawurlencode($chargeId));
        if (! $res->successful()) {
            throw new RuntimeException('Culqi: no se pudo consultar el cargo ('.$res->status().').');
        }

        return $this->fromCharge($res->json() ?: []);
    }

    public function refund(object $gateway, array $secrets, string $chargeId, Money $amount, string $idempotencyKey, string $reason): GatewayResult
    {
        $res = $this->http($secrets)->withHeaders(['Idempotency-Key' => $idempotencyKey])->post(self::API.'/refunds', [
            'amount' => Soles::cents($amount), 'charge_id' => $chargeId, 'reason' => 'solicitud_comprador',
        ]);
        $j = $res->json() ?: [];
        if ($res->status() >= 500) {
            throw new RuntimeException('Culqi: no se pudo pedir el reembolso.');
        }
        $ok = ($j['object'] ?? '') === 'refund';

        return new GatewayResult((string) ($j['id'] ?? 'ref_'.substr(hash('sha256', $idempotencyKey), 0, 16)), $ok ? 'succeeded' : 'failed', $amount, 'refund',
            message: $ok ? null : (string) ($j['user_message'] ?? $j['merchant_message'] ?? 'Culqi rechazó el reembolso.'), raw: $this->clean($j));
    }

    public function verifyWebhook(object $gateway, string $webhookSecret, string $rawBody, array $headers): bool
    {
        $auth = (string) ($headers['authorization'][0] ?? $headers['authorization'] ?? '');
        if ($webhookSecret === '' || ! str_starts_with($auth, 'Basic ')) {
            return false;
        }

        return hash_equals($webhookSecret, (string) base64_decode(substr($auth, 6), true));
    }

    public function parseWebhook(string $rawBody, array $headers): WebhookEvent
    {
        $e = json_decode($rawBody, true) ?: [];
        $data = is_string($e['data'] ?? null) ? (json_decode($e['data'], true) ?: []) : ($e['data'] ?? []);
        $result = ($data['object'] ?? '') === 'refund'
            ? new GatewayResult((string) ($data['id'] ?? ''), 'succeeded', Soles::fromCents((int) ($data['amount'] ?? 0)), 'refund', raw: ['type' => $e['type'] ?? null])
            : $this->fromCharge($data, ['type' => $e['type'] ?? null]);

        return new WebhookEvent((string) ($e['id'] ?? ''), $result);
    }

    public function test(object $gateway, array $secrets): array
    {
        if (($secrets['secret_key'] ?? '') === '') {
            return [false, 'Falta la llave secreta.'];
        }
        $res = $this->http($secrets)->get(self::API.'/charges', ['limit' => 1]);

        return $res->successful()
            ? [true, 'Culqi respondió con la llave secreta'.(str_starts_with((string) $secrets['secret_key'], 'sk_test') ? ' de integración (pruebas).' : ' de producción.')]
            : [false, 'Culqi rechazó la llave secreta ('.$res->status().').'];
    }

    /** Cargo de Culqi → estado: con reembolsos, parcial o total; venta exitosa = aprobado; si no, rechazado. */
    private function fromCharge(array $c, array $extra = []): GatewayResult
    {
        $amount = Soles::fromCents((int) ($c['amount'] ?? 0));
        $refunded = Soles::fromCents((int) ($c['total_refunded'] ?? $c['amount_refunded'] ?? 0));
        $ok = ($c['outcome']['type'] ?? '') === 'venta_exitosa';
        $status = match (true) {
            $ok && $refunded->isPositive() && $refunded->isGreaterThanOrEqualTo($amount) => 'refunded',
            $ok && $refunded->isPositive() => 'partially_refunded',
            $ok => 'succeeded',
            default => 'failed',
        };
        $src = $c['source'] ?? [];
        $yape = str_starts_with((string) ($src['id'] ?? ''), 'ype_');

        return new GatewayResult((string) ($c['id'] ?? ''), $status, $amount, 'charge', $c['metadata']['order_id'] ?? null, $yape ? 'yape' : 'card',
            $src['iin']['card_brand'] ?? null, $src['last_four'] ?? null, $ok ? null : (string) ($c['outcome']['user_message'] ?? ''), $this->clean($c) + $extra);
    }

    private function http(array $secrets): PendingRequest
    {
        return Http::timeout(30)->acceptJson()->withToken((string) ($secrets['secret_key'] ?? ''));
    }

    /** Respuesta sin datos de la tarjeta ni del titular (RN-VTA-03): solo id, estado, montos y referencias. */
    private function clean(array $j): array
    {
        return array_intersect_key($j, array_flip(['object', 'id', 'type', 'amount', 'currency_code', 'outcome', 'reference_code', 'charge_id', 'action_code', 'merchant_message', 'creation_date']));
    }
}
