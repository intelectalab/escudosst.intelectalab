<?php

namespace App\Modules\AUL\Payments;

use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Core\Support\Soles;
use App\Modules\AUL\AulAlerts;
use App\Modules\AUL\VtaSales;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pago en línea de la venta de cursos (M-VTA RN-VTA-04 a 09), sobre el contrato PaymentGateway:
 *  - llaves secretas cifradas por la aplicación; la tabla guarda solo la referencia (RN-VTA-04);
 *  - cargo con idempotency_key por pedido e intento: un intento pendiente no se repite y reintentar no cobra dos veces (RN-VTA-08);
 *  - el pedido se da por pagado solo por webhook firmado o por consulta a la pasarela, nunca por la respuesta del navegador;
 *  - cada evento queda en payment_transactions (inalterable) con la restricción única (pasarela, id externo): el mismo
 *    evento repetido se responde como recibido sin efectos y un estado nunca retrocede (RN-VTA-07);
 *  - conciliación: los pedidos pendientes sin webhook pasado vta_reconcile_after_minutes se consultan a la pasarela (RN-VTA-09).
 * Ningún dato de tarjeta se recibe, guarda ni registra (RN-VTA-03): las cargas útiles se limpian antes de guardarse.
 */
final class Gateways
{
    public const PROVIDERS = ['culqi' => 'Culqi', 'niubiz' => 'Niubiz', 'izipay' => 'Izipay', 'mercadopago' => 'Mercado Pago', 'fake' => FakeGateway::LABEL];

    public const METHODS = ['card', 'yape', 'plin', 'pagoefectivo', 'transfer', 'other'];

    private const CARD_KEYS = ['card_number', 'pan', 'cvv', 'cvc', 'cvv2', 'security_code', 'number', 'expiration_month', 'expiration_year', 'exp_month', 'exp_year', 'expiry'];

    public static function driver(?string $provider): ?PaymentGateway
    {
        $class = config('vta.payment_drivers', [])[(string) $provider] ?? null;

        return $class ? app($class) : null;
    }

    public static function integrated(?string $provider): bool
    {
        return isset(config('vta.payment_drivers', [])[(string) $provider]);
    }

    public static function ref(string $key): string
    {
        return "app-encrypted://payment_gateways/secrets_enc#{$key}";
    }

    /** @return array{secret_key?: string, webhook_secret?: string} */
    public static function secrets(object $gw): array
    {
        try {
            return $gw->secrets_enc ? (json_decode(FieldCipher::decrypt($gw->secrets_enc), true) ?: []) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** Pasarela activa de la empresa con su implementación integrada; null = el pago en línea no está disponible. */
    public static function active(): ?object
    {
        foreach (DB::select('select * from payment_gateways where is_active and deleted_at is null order by is_default desc, created_at') as $g) {
            if (self::integrated($g->provider)) {
                return $g;
            }
        }

        return null;
    }

    /**
     * Crea (o retoma) el cargo del pedido con el token del navegador. No marca el pedido como pagado: eso llega por webhook
     * o consulta. Si ya hay un intento pendiente, no se crea otro.
     *
     * @return array{status: string, charge: ?string, message: ?string}
     */
    public static function charge(object $gw, object $order, string $token, ?string $method): array
    {
        $last = self::lastCharge($order->id);
        if ($last && $last->status === 'pending') {
            return ['status' => 'pending', 'charge' => $last->provider_reference, 'message' => null];
        }
        if ($last && $last->status === 'succeeded') {
            return ['status' => 'succeeded', 'charge' => $last->provider_reference, 'message' => null];
        }
        $attempt = (int) DB::selectOne("select count(distinct idempotency_key) as n from payment_transactions where order_id = ? and kind = 'charge'", [$order->id])->n + 1;
        $key = "{$order->id}:{$attempt}";
        if ($order->status === 'failed') {   // failed → pending_payment (reintento)
            DB::update("update orders set status = 'pending_payment', updated_at = now() where id = ? and status = 'failed'", [$order->id]);
        }
        DB::update('update orders set payment_gateway_id = ?, updated_at = now() where id = ?', [$gw->id, $order->id]);
        $r = self::driver($gw->provider)->createCharge($gw, self::secrets($gw), [
            'amount' => Soles::of($order->total), 'currency' => $order->currency ?: 'PEN', 'token' => $token, 'idempotency_key' => $key, 'order_id' => $order->id,
            'order_number' => $order->order_number, 'email' => $order->buyer_email, 'description' => 'Pedido '.$order->order_number, 'method' => $method,
        ]);
        self::record($gw, $order, $r, 'api_response', $r->id.':created:'.$key, false, $key);

        return ['status' => $r->status, 'charge' => $r->id, 'message' => $r->message];
    }

    /** Consulta a la pasarela el último cargo del pedido y aplica el resultado (página de resultado y conciliación). */
    public static function query(object $order): ?string
    {
        $last = self::lastCharge($order->id);
        $gw = $last ? DB::selectOne('select * from payment_gateways where id = ?', [$last->payment_gateway_id]) : null;
        $driver = $gw ? self::driver($gw->provider) : null;
        if (! $driver || ! $last->provider_reference) {
            return null;
        }
        $r = $driver->getCharge($gw, self::secrets($gw), $last->provider_reference);

        return self::apply($gw, $order, $r, 'reconciliation', $r->id.':'.$r->status, false);
    }

    /**
     * Guarda el evento y aplica su efecto en el pedido. 'duplicate' = ya se había recibido (sin efectos);
     * 'applied' = cambió el pedido; 'recorded' = quedó registrado sin cambiar el pedido (estado igual o anterior).
     */
    public static function apply(object $gw, object $order, GatewayResult $r, string $source, string $externalId, bool $verified): string
    {
        // El mismo estado del mismo cargo ya confirmado (por webhook o consulta) no se registra otra vez.
        if ($r->id !== '' && DB::selectOne("select 1 as ok from payment_transactions where payment_gateway_id = ? and provider_reference = ? and kind = ? and status = ?
                                              and source in ('webhook', 'reconciliation') limit 1", [$gw->id, $r->id, $r->kind, $r->status])) {
            return 'duplicate';
        }
        if (! self::record($gw, $order, $r, $source, $externalId, $verified)) {
            return 'duplicate';
        }
        if ($r->kind !== 'charge') {
            return 'recorded';
        }
        $o = DB::selectOne('select * from orders where id = ? for update', [$order->id]);
        if ($r->status === 'succeeded' && in_array($o->status, ['pending_payment', 'failed', 'expired'], true)) {
            DB::update("update orders set status = 'paid', paid_at = now(), payment_gateway_id = ?, updated_at = now() where id = ?", [$gw->id, $o->id]);
            VtaSales::deliver($o, null, true);
            VtaSales::afterPaid($o);

            return 'applied';
        }
        if ($r->status === 'failed' && $o->status === 'pending_payment') {
            DB::update("update orders set status = 'failed', updated_at = now() where id = ?", [$o->id]);
            self::rejectedMail($o, $r->message);

            return 'applied';
        }

        return 'recorded';
    }

    /**
     * Reembolso en la pasarela contra el cobro en línea del pedido (RN-VTA-18). null = el pedido no se cobró en línea o su
     * pasarela no está integrada (reembolso manual).
     */
    public static function refund(object $order, Money $amount, string $reason): ?GatewayResult
    {
        $charge = DB::selectOne("select * from payment_transactions where order_id = ? and kind = 'charge' and status = 'succeeded' order by received_at desc limit 1", [$order->id]);
        $gw = $charge ? DB::selectOne('select * from payment_gateways where id = ?', [$charge->payment_gateway_id]) : null;
        $driver = $gw ? self::driver($gw->provider) : null;
        if (! $driver) {
            return null;
        }
        $n = (int) DB::selectOne("select count(*) as n from payment_transactions where order_id = ? and kind = 'refund' and status = 'succeeded'", [$order->id])->n + 1;
        $key = "refund:{$order->id}:{$n}";
        $r = $driver->refund($gw, self::secrets($gw), (string) $charge->provider_reference, $amount, $key, $reason);
        self::record($gw, $order, $r, 'api_response', $r->id.':'.$r->status, false, $key);
        if ($r->status === 'succeeded') {
            self::chargeRefunded($gw, $order, $charge);
        }

        return $r;
    }

    /**
     * M-VTA §9: el cobro pasa de succeeded a partially_refunded o refunded por sus transacciones de reembolso. La tabla es
     * inalterable, así que el nuevo estado del cobro queda como un evento más del mismo cargo (único por pasarela e id externo).
     */
    private static function chargeRefunded(object $gw, object $order, object $charge): void
    {
        $refunded = Soles::of(DB::selectOne("select coalesce(sum(amount), 0) as s from payment_transactions where order_id = ? and kind = 'refund' and status = 'succeeded'", [$order->id])->s);
        $state = $refunded->isGreaterThanOrEqualTo(Soles::of($charge->amount)) ? 'refunded' : 'partially_refunded';
        $n = (int) DB::selectOne("select count(*) as n from payment_transactions where order_id = ? and kind = 'refund' and status = 'succeeded'", [$order->id])->n;
        self::record($gw, $order, new GatewayResult((string) $charge->provider_reference, $state, Soles::of($charge->amount), 'charge', $order->id, $charge->method,
            raw: ['refunded_total' => Soles::str($refunded)]), 'api_response', $charge->provider_reference.':'.$state.':'.$n, false, $charge->idempotency_key);
    }

    /** Pedidos pendientes sin webhook pasado vta_reconcile_after_minutes: se consultan a la pasarela (RN-VTA-09). */
    public static function reconcile(): int
    {
        $after = max(1, (int) LegalParams::number('vta_reconcile_after_minutes', 30));
        $n = 0;
        foreach (DB::select(
            "select o.* from orders o where o.deleted_at is null and o.status = 'pending_payment' and o.payment_gateway_id is not null

                and exists (select 1 from payment_transactions t where t.order_id = o.id and t.kind = 'charge')
                and not exists (select 1 from payment_transactions t where t.order_id = o.id and t.source = 'webhook' and t.received_at > now() - make_interval(mins => ?))
                and (select max(t.received_at) from payment_transactions t where t.order_id = o.id) <= now() - make_interval(mins => ?)
              order by o.created_at limit 100", [$after, $after]) as $o) {
            try {
                if (DB::transaction(fn () => self::query($o)) === 'applied') {
                    $n++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /** Último cargo del pedido (estado más reciente del último intento). */
    public static function lastCharge(string $orderId): ?object
    {
        // El cargo del último intento (la clave de idempotencia lleva el número de intento) y, de ese cargo, su último estado.
        // No basta la hora: dos eventos de la misma transacción comparten now().
        return DB::selectOne("select * from payment_transactions t where t.order_id = ? and t.kind = 'charge'
                                and (t.provider_reference is not distinct from (select a.provider_reference from payment_transactions a
                                       where a.order_id = t.order_id and a.kind = 'charge' and a.idempotency_key is not null
                                       order by split_part(a.idempotency_key, ':', 2)::int desc limit 1)
                                     or not exists (select 1 from payment_transactions a where a.order_id = t.order_id and a.kind = 'charge' and a.idempotency_key is not null))
                              order by t.received_at desc, (t.status <> 'pending') desc, t.created_at desc limit 1", [$orderId]);
    }

    /** Quita de la carga útil cualquier dato de tarjeta antes de guardarla (RN-VTA-03). */
    public static function clean(array $payload): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::CARD_KEYS, true)) {
                continue;
            }
            $out[$k] = is_array($v) ? self::clean($v) : $v;
        }

        return $out;
    }

    /** Inserta el evento en payment_transactions; false si (pasarela, id externo) ya existía. */
    private static function record(object $gw, object $order, GatewayResult $r, string $source, string $externalId, bool $verified, ?string $idempotency = null): bool
    {
        $payload = json_encode(self::clean($r->raw), JSON_UNESCAPED_UNICODE) ?: '{}';
        $row = DB::selectOne(
            "insert into payment_transactions (company_id, order_id, payment_gateway_id, provider, external_id, provider_reference, kind, status, amount, method, card_brand, card_last4,
                idempotency_key, payload, payload_sha256, signature_verified, source)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, decode(?, 'hex'), ?, ?)
             on conflict (payment_gateway_id, external_id) do nothing returning id",
            [$order->company_id, $order->id, $gw->id, $gw->provider, mb_substr($externalId, 0, 200), $r->id ?: null, $r->kind, $r->status, Soles::str($r->amount),
                in_array($r->method, self::METHODS, true) ? $r->method : ($r->method ? 'other' : null), $r->cardBrand ? mb_substr($r->cardBrand, 0, 30) : null,
                $r->cardLast4 && preg_match('/^\d{4}$/', $r->cardLast4) ? $r->cardLast4 : null,
                $idempotency ?? DB::selectOne('select idempotency_key from payment_transactions where order_id = ? and provider_reference = ? and idempotency_key is not null limit 1', [$order->id, $r->id])?->idempotency_key,
                $payload, hash('sha256', $payload), $verified ? 'true' : 'false', $source]);

        return $row !== null;
    }

    /** M-VTA §10 «Pago rechazado» → comprador, por correo, al recibir el evento. */
    private static function rejectedMail(object $o, ?string $why): void
    {
        $name = $o->buyer_type === 'company' ? (string) $o->buyer_legal_name : explode(' ', (string) $o->buyer_name)[0];
        AulAlerts::learnerMail((string) $o->buyer_email, $name, 'Tu pago no se completó',
            "El pago de tu pedido {$o->order_number} (S/ ".number_format((float) $o->total, 2).') fue rechazado'.($why ? ": {$why}" : '').'. No se hizo ningún cobro. Puedes intentarlo de nuevo con otro medio de pago.',
            'vta.payment_rejected:'.$o->id.':'.DB::selectOne("select count(*) as n from payment_transactions where order_id = ? and status = 'failed'", [$o->id])->n);
    }
}
