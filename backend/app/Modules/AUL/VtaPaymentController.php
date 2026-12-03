<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Payments\FakeGateway;
use App\Modules\AUL\Payments\Gateways;
use App\Modules\NOT\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pago en línea de la venta de cursos (M-VTA SCR-VTA-16 y 17, RN-VTA-05 a 08), sin sesión:
 *  GET  /public/courses/{catalog}/orders/{number}?key=          SCR-VTA-17 resultado del pago: pagado (acceso al curso), pendiente de
 *                                                              confirmación o rechazado con opción de reintentar; si está pendiente
 *                                                              y hay cargo, se consulta a la pasarela (nunca se confía en la redirección)
 *  POST /public/courses/{catalog}/orders/{number}/pay {key, token, method?}   crea el cargo con el token del formulario de la pasarela
 *  POST /public/courses/{catalog}/orders/{number}/simulate {key, status}      solo con el simulador de pruebas: la «pasarela» envía
 *                                                              su aviso firmado al webhook (status: succeeded o failed)
 *  POST /webhooks/payments/{gateway}                           webhook de la pasarela de cada empresa (RN-VTA-06 y 07)
 * {key} es la clave de idempotencia con que el navegador creó el pedido: solo quien hizo el pedido consulta y paga.
 * Sin pasarela activa e integrada el pago en línea no está disponible y la empresa cobra con pago manual.
 */
class VtaPaymentController extends Controller
{
    /** ¿Se puede pagar en línea en la empresa del contexto? (para el catálogo y el resultado; sin datos secretos) */
    public static function availability(): array
    {
        $g = Gateways::active();

        return $g ? ['available' => true, 'provider' => $g->provider, 'test_mode' => $g->mode === 'test',
            'label' => $g->provider === 'fake' ? FakeGateway::LABEL : Gateways::PROVIDERS[$g->provider], 'methods' => self::arr($g->allowed_methods)]
            : ['available' => false, 'message' => 'El pago en línea aún no está disponible: la empresa te indicará cómo pagar.'];
    }

    public function status(Request $request, string $catalog, string $number): JsonResponse
    {
        $key = (string) $request->query('key', '');

        return $this->inCatalog($catalog, function () use ($number, $key) {
            $o = $this->order($number, $key);
            if ($o->status === 'pending_payment' && Gateways::lastCharge($o->id)) {
                Gateways::query($o);   // confirmación por consulta a la pasarela (RN-VTA-08)
                $o = DB::selectOne('select * from orders where id = ?', [$o->id]);
            }

            return response()->json(['data' => $this->state($o)]);
        });
    }

    public function pay(Request $request, string $catalog, string $number): JsonResponse
    {
        $d = $request->validate(['key' => ['required', 'string', 'max:80'], 'token' => ['required', 'string', 'max:200'], 'method' => ['nullable', 'in:card,yape,plin,pagoefectivo,transfer,other']],
            ['token.required' => 'El formulario de pago no entregó el token: inténtalo de nuevo.']);

        return $this->inCatalog($catalog, function () use ($d, $number) {
            $o = DB::selectOne('select * from orders where id = ? for update', [$this->order($number, $d['key'])->id]);
            if ($o->status === 'expired' || ($o->status === 'pending_payment' && $o->expires_at && strtotime($o->expires_at) <= time())) {
                throw new ApiProblem(409, 'conflict', 'Pedido vencido', 'El pedido venció sin pago y liberó sus cupos: haz un pedido nuevo.');
            }
            if (! in_array($o->status, ['pending_payment', 'failed'], true)) {
                throw new ApiProblem(409, 'conflict', 'Pedido cerrado', 'Este pedido ya no está pendiente de pago.');
            }
            $g = Gateways::active() ?? throw new ApiProblem(409, 'conflict', 'Pago en línea no disponible', 'El pago en línea aún no está disponible: la empresa te indicará cómo pagar.');
            $r = Gateways::charge($g, $o, $d['token'], $d['method'] ?? null);
            $o = DB::selectOne('select * from orders where id = ?', [$o->id]);

            return response()->json(['data' => $this->state($o) + ['charge_status' => $r['status'], 'charge_message' => $r['message']]]);
        });
    }

    public function simulate(Request $request, string $catalog, string $number): JsonResponse
    {
        $d = $request->validate(['key' => ['required', 'string', 'max:80'], 'status' => ['required', 'in:succeeded,failed']]);

        return $this->inCatalog($catalog, function () use ($d, $number) {
            $o = $this->order($number, $d['key']);
            $t = Gateways::lastCharge($o->id);
            $g = $t ? DB::selectOne('select * from payment_gateways where id = ?', [$t->payment_gateway_id]) : null;
            if (! $g || $g->provider !== 'fake' || $g->mode !== 'test') {
                throw new ApiProblem(409, 'conflict', 'Solo en el simulador', 'Esta acción solo existe con el simulador de pruebas de la pasarela.');
            }
            $ev = FakeGateway::settle($g, (string) $t->provider_reference, $d['status'], (string) (Gateways::secrets($g)['webhook_secret'] ?? ''));
            self::receive($g->id, $ev['body'], ['x-fake-signature' => [$ev['signature']]]);

            return response()->json(['data' => $this->state(DB::selectOne('select * from orders where id = ?', [$o->id]))]);
        });
    }

    public function webhook(Request $request, string $gateway): JsonResponse
    {
        [$code, $body] = self::receive($gateway, $request->getContent(), $request->headers->all());

        return response()->json($body, $code);
    }

    /**
     * Recibe un aviso de la pasarela: firma válida con el secreto de esa pasarela (RN-VTA-06; si no, se rechaza, se registra
     * y no cambia nada) e idempotencia por (pasarela, id del evento) y por estado (RN-VTA-07).
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function receive(string $gatewayId, string $raw, array $headers): array
    {
        if (! Str::isUuid($gatewayId)) {
            return [404, ['received' => false]];
        }
        $ctx = null;
        foreach (array_keys(Gateways::PROVIDERS) as $p) {
            if ($ctx = DB::selectOne('select * from payment_gateway_webhook_context(?::uuid, ?)', [$gatewayId, $p])) {
                break;
            }
        }
        $driver = $ctx ? Gateways::driver($ctx->provider) : null;
        if (! $ctx || ! $driver) {
            return [404, ['received' => false]];
        }
        $headers = array_change_key_case($headers, CASE_LOWER);

        return DB::transaction(function () use ($ctx, $driver, $raw, $headers) {
            DbContext::setCompany($ctx->company_id);

            return VtaSales::asCompany($ctx->company_id, function () use ($ctx, $driver, $raw, $headers) {
                $g = DB::selectOne('select * from payment_gateways where id = ? for update', [$ctx->payment_gateway_id]);
                $secret = (string) (Gateways::secrets($g)['webhook_secret'] ?? '');
                if (! $driver->verifyWebhook($g, $secret, $raw, $headers)) {
                    self::invalidSignature($g, $raw);

                    return [401, ['received' => false, 'error' => 'invalid_signature']];
                }
                DB::update('update payment_gateways set invalid_signature_count = 0, last_webhook_at = now(), updated_at = now() where id = ?', [$g->id]);
                try {
                    $ev = $driver->parseWebhook($raw, $headers);
                } catch (\Throwable $e) {
                    DB::update('update payment_gateways set last_error = ? where id = ?', ['Aviso de la pasarela que no se pudo leer: '.mb_substr($e->getMessage(), 0, 200), $g->id]);

                    return [422, ['received' => false]];
                }
                $r = $ev->result;
                $order = $r->orderRef && Str::isUuid($r->orderRef) ? DB::selectOne('select * from orders where id = ? and deleted_at is null', [$r->orderRef]) : null;
                $order ??= DB::selectOne('select o.* from orders o join payment_transactions t on t.order_id = o.id where t.payment_gateway_id = ? and t.provider_reference = ? limit 1', [$g->id, $r->id]);
                if ($ev->eventId === '' || ! $order) {
                    DB::update('update payment_gateways set last_error = ? where id = ?', ['Aviso de la pasarela sin pedido reconocible (evento '.mb_substr($ev->eventId, 0, 80).').', $g->id]);

                    return [202, ['received' => true, 'result' => 'ignored']];
                }

                return [200, ['received' => true, 'result' => Gateways::apply($g, $order, $r, 'webhook', $ev->eventId, true)]];
            });
        });
    }

    /** Firma inválida: se registra en la bitácora sin efectos y, al superar el umbral, se avisa al administrador de cuenta. */
    private static function invalidSignature(object $g, string $raw): void
    {
        $n = (int) DB::selectOne('update payment_gateways set invalid_signature_count = invalid_signature_count + 1, last_error = ?, updated_at = now() where id = ? returning invalid_signature_count as n',
            ['Webhook con firma inválida', $g->id])->n;
        DB::insert("insert into audit_logs (company_id, actor_type, action, module_code, entity_type, entity_id, changes) values (?, 'public', 'webhook_invalid_signature', 'VTA', 'payment_gateways', ?, ?::jsonb)",
            [$g->company_id, $g->id, json_encode(['provider' => $g->provider, 'consecutive' => $n, 'body_sha256' => hash('sha256', $raw)])]);
        $limit = (int) LegalParams::number('webhook_invalid_signature_threshold', 5);
        if ($n === $limit + 1) {
            Notify::users(Notify::roles(['account_admin']), 'vta.webhook_invalid_signature', 'VTA', $g->id, 'Webhook de la pasarela con firma inválida',
                "La pasarela «{$g->name}» recibió {$n} avisos seguidos con firma inválida. Revisa el secreto del webhook o si alguien intenta enviar avisos falsos.",
                '/m/vta', 'high', 'vta.webhook_invalid_signature:'.$g->id.':'.date('Y-m-d H'), $g->company_id, true);
        }
    }

    /** Estado para la página de resultado (SCR-VTA-17); nunca datos de tarjeta. */
    private function state(object $o): array
    {
        $state = match ($o->status) {
            'paid', 'fulfilled', 'partially_refunded', 'refunded' => 'paid',
            'failed' => 'rejected',
            'expired', 'cancelled' => 'closed',

            default => Gateways::lastCharge($o->id) ? 'pending_confirmation' : 'awaiting_payment',
        };
        $online = self::availability();
        if ($online['available'] && in_array($state, ['awaiting_payment', 'rejected'], true)) {
            $online['checkout'] = Gateways::driver($online['provider'])->checkout(Gateways::active(), $o);
        }

        return ['order_number' => $o->order_number, 'total' => (float) $o->total, 'currency' => $o->currency ?: 'PEN', 'status' => $o->status, 'state' => $state,
            'expires_at' => $o->expires_at, 'online_payment' => $online,
            'can_simulate' => $state === 'pending_confirmation' && $online['available'] && $online['provider'] === 'fake'];
    }

    private function order(string $number, string $key): object
    {
        $o = $key !== '' ? DB::selectOne('select * from orders where order_number = ? and idempotency_key = ? and deleted_at is null', [$number, $key]) : null;

        return $o ?? throw ApiProblem::notFound('No encontramos ese pedido.');
    }

    /** Empresa del catálogo (VTA activo) y contexto RLS, como el catálogo público. */
    private function inCatalog(string $catalog, callable $fn): JsonResponse
    {
        $ref = strtolower($catalog);
        $isId = Str::isUuid($ref);
        $c = ($isId || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $ref)) ? DB::connection('platform')->selectOne(
            "select c.id from companies c where c.deleted_at is null and c.status = 'active'
                and exists (select 1 from feature_flags f where f.company_id = c.id and f.module_code = 'VTA' and f.mode = 'enabled' and f.deleted_at is null)
                and ".($isId ? 'c.id = ?::uuid' : 'c.catalog_slug = ?'), [$ref]) : null;
        if (! $c) {
            throw ApiProblem::notFound('Este catálogo de cursos no existe o no está disponible.');
        }

        return DB::transaction(function () use ($c, $fn) {
            DbContext::setCompany($c->id);

            return VtaSales::asCompany($c->id, $fn);
        });
    }

    private static function arr(mixed $v): array
    {
        return is_array($v) ? $v : array_values(array_filter(explode(',', trim((string) $v, '{}'))));
    }
}
