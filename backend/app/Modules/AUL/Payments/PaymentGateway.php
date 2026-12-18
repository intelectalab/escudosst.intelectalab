<?php

namespace App\Modules\AUL\Payments;

use Brick\Money\Money;

/**
 * Contrato de una pasarela de pagos para la venta de cursos (M-VTA RN-VTA-05, docs/09 §12): crear el cargo, consultarlo,
 * reembolsarlo y verificar el webhook. La elección entre Culqi, Niubiz, Izipay o Mercado Pago no cambia el módulo: cada
 * pasarela es una clase que implementa este contrato y se registra en config/vta.php (payment_drivers).
 *
 * Reglas que cumple toda implementación:
 *  - Jamás recibe, guarda ni registra datos de tarjeta (RN-VTA-03): el navegador tokeniza con el formulario de la pasarela y
 *    aquí llega solo el token de un solo uso.
 *  - createCharge usa la clave de idempotencia recibida (una por pedido e intento, RN-VTA-08): reintentar no cobra dos veces.
 *  - Los secretos llegan descifrados en $secrets (secret_key, webhook_secret) y nunca se devuelven ni se escriben en logs.
 */
interface PaymentGateway
{
    /**
     * Datos públicos para el formulario de la pasarela en el navegador (llave pública, medios habilitados, monto). Sin secretos.
     *
     * @return array<string, mixed>
     */
    public function checkout(object $gateway, object $order): array;

    /**
     * Crea el cargo con el token del navegador.
     *
     * @param  array{amount: Money, currency: string, token: string, idempotency_key: string, order_id: string, order_number: string, email: string, description: string, method: ?string}  $charge
     */
    public function createCharge(object $gateway, array $secrets, array $charge): GatewayResult;

    /** Consulta el estado de un cargo en la pasarela (conciliación y página de resultado). */
    public function getCharge(object $gateway, array $secrets, string $chargeId): GatewayResult;

    /** Reembolso total o parcial contra el cargo original (RN-VTA-18). */
    public function refund(object $gateway, array $secrets, string $chargeId, Money $amount, string $idempotencyKey, string $reason): GatewayResult;

    /** ¿La firma del webhook es válida con el secreto de esta pasarela? (HMAC u otro mecanismo de la pasarela, RN-VTA-06). */
    public function verifyWebhook(object $gateway, string $webhookSecret, string $rawBody, array $headers): bool;

    /** Evento del webhook ya verificado: id del evento y estado del cargo o reembolso. */
    public function parseWebhook(string $rawBody, array $headers): WebhookEvent;

    /**
     * Prueba la conexión en el entorno de pruebas (SCR-VTA-10).
     *
     * @return array{0: bool, 1: string}
     */
    public function test(object $gateway, array $secrets): array;
}
