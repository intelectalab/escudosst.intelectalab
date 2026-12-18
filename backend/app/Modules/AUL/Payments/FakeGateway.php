<?php

namespace App\Modules\AUL\Payments;

use App\Core\Support\Soles;
use Brick\Money\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Simulador de pruebas de la pasarela (docs/13 DA-24: «PaymentGateway con simulador fake»). No cobra dinero real ni se
 * conecta con nadie: sirve para probar el flujo completo de la venta en línea mientras no se elija la pasarela.
 * Solo se puede usar en modo de pruebas (restricción ck_payment_gateways_fake_test).
 *
 *  - El «formulario» entrega uno de estos tokens: tok_fake_paid (aprobado), tok_fake_pending (queda pendiente) o
 *    tok_fake_rejected (rechazado). Ningún dato de tarjeta.
 *  - El cargo se guarda en caché por su clave de idempotencia: repetir la misma clave devuelve el mismo cargo (no cobra dos veces).
 *  - El webhook va firmado con HMAC-SHA256 del cuerpo y el secreto del webhook, en la cabecera X-Fake-Signature.
 */
final class FakeGateway implements PaymentGateway
{
    public const LABEL = 'Simulador de pruebas: no cobra dinero real';

    public const TOKENS = ['tok_fake_paid' => 'succeeded', 'tok_fake_pending' => 'pending', 'tok_fake_rejected' => 'failed'];

    public function checkout(object $gateway, object $order): array
    {
        return ['provider' => 'fake', 'label' => self::LABEL, 'public_key' => $gateway->public_key,
            'tokens' => [['token' => 'tok_fake_paid', 'label' => 'Simular pago aprobado'], ['token' => 'tok_fake_pending', 'label' => 'Simular pago pendiente'],
                ['token' => 'tok_fake_rejected', 'label' => 'Simular pago rechazado']]];
    }

    public function createCharge(object $gateway, array $secrets, array $charge): GatewayResult
    {
        $key = 'vta-fake:idem:'.$gateway->id.':'.$charge['idempotency_key'];
        $id = Cache::get($key);
        if (! $id) {
            $id = 'chr_fake_'.Str::lower(Str::random(16));
            $status = self::TOKENS[$charge['token']] ?? 'failed';
            Cache::put($this->k($gateway, $id), ['status' => $status, 'amount' => Soles::str($charge['amount']), 'order' => $charge['order_id'], 'refunded' => '0.00'], now()->addDays(30));
            Cache::put($key, $id, now()->addDays(30));
        }

        return $this->result($gateway, $id);
    }

    public function getCharge(object $gateway, array $secrets, string $chargeId): GatewayResult
    {
        return $this->result($gateway, $chargeId);
    }

    public function refund(object $gateway, array $secrets, string $chargeId, Money $amount, string $idempotencyKey, string $reason): GatewayResult
    {
        $c = Cache::get($this->k($gateway, $chargeId));
        if (! $c || $c['status'] !== 'succeeded' || Soles::of($c['refunded'])->plus($amount)->isGreaterThan(Soles::of($c['amount']))) {
            return new GatewayResult('ref_fake_'.substr(hash('sha256', $idempotencyKey), 0, 16), 'failed', $amount, 'refund', $c['order'] ?? null, message: 'El simulador rechazó el reembolso.');
        }
        $refKey = 'vta-fake:refund:'.$gateway->id.':'.$idempotencyKey;
        if (! Cache::has($refKey)) {
            $c['refunded'] = Soles::str(Soles::of($c['refunded'])->plus($amount));
            Cache::put($this->k($gateway, $chargeId), $c, now()->addDays(30));
            Cache::put($refKey, 1, now()->addDays(30));
        }

        return new GatewayResult('ref_fake_'.substr(hash('sha256', $idempotencyKey), 0, 16), 'succeeded', $amount, 'refund', $c['order']);
    }

    public function verifyWebhook(object $gateway, string $webhookSecret, string $rawBody, array $headers): bool
    {
        $sig = (string) ($headers['x-fake-signature'][0] ?? $headers['x-fake-signature'] ?? '');

        return $webhookSecret !== '' && $sig !== '' && hash_equals(self::sign($rawBody, $webhookSecret), $sig);
    }

    public function parseWebhook(string $rawBody, array $headers): WebhookEvent
    {
        $e = json_decode($rawBody, true) ?: [];
        $d = $e['data'] ?? [];

        return new WebhookEvent((string) ($e['id'] ?? ''), new GatewayResult((string) ($d['charge_id'] ?? ''), (string) ($d['status'] ?? 'pending'), Soles::of($d['amount'] ?? 0),
            (string) ($d['kind'] ?? 'charge'), $d['order_id'] ?? null, 'card', raw: ['type' => $e['type'] ?? null]));
    }

    public function test(object $gateway, array $secrets): array
    {
        return ($secrets['webhook_secret'] ?? '') !== ''
            ? [true, 'Simulador listo: no cobra dinero real. Usa los botones del simulador al pagar un pedido.']
            : [false, 'Falta el secreto del webhook (el simulador firma sus avisos con él).'];
    }

    /** Firma de un aviso del simulador (la usa también «Simular aviso de la pasarela»). */
    public static function sign(string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $rawBody, $secret);
    }

    /** Cambia el estado de un cargo pendiente del simulador (lo que haría la pasarela real) y devuelve el aviso firmado. */
    public static function settle(object $gateway, string $chargeId, string $status, string $secret): array
    {
        $c = Cache::get('vta-fake:charge:'.$gateway->id.':'.$chargeId) ?? throw new \RuntimeException('El simulador no conoce ese cargo.');
        $c['status'] = $status;
        Cache::put('vta-fake:charge:'.$gateway->id.':'.$chargeId, $c, now()->addDays(30));
        $body = json_encode(['id' => 'evt_fake_'.Str::lower(Str::random(16)), 'type' => 'charge.'.$status,
            'data' => ['charge_id' => $chargeId, 'status' => $status, 'amount' => $c['amount'], 'order_id' => $c['order'], 'kind' => 'charge']]);

        return ['body' => $body, 'signature' => self::sign($body, $secret)];
    }

    private function k(object $gateway, string $id): string
    {
        return 'vta-fake:charge:'.$gateway->id.':'.$id;
    }

    private function result(object $gateway, string $id): GatewayResult
    {
        $c = Cache::get($this->k($gateway, $id));
        if (! $c) {
            return new GatewayResult($id, 'failed', Soles::zero(), message: 'El simulador no conoce ese cargo.');
        }

        return new GatewayResult($id, $c['status'], Soles::of($c['amount']), 'charge', $c['order'], 'card', 'Simulador', '4242',
            $c['status'] === 'failed' ? 'Pago rechazado por el simulador.' : null, ['simulated' => true, 'status' => $c['status']]);
    }
}
