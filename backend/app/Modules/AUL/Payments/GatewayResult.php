<?php

namespace App\Modules\AUL\Payments;

use Brick\Money\Money;

/**
 * Respuesta de la pasarela sobre un cargo o reembolso, ya traducida a los estados de payment_transactions (M-VTA §9:
 * created → pending → succeeded / failed; succeeded → refunded / partially_refunded). Un cargo que la pasarela cancela o
 * anula se informa como failed. $raw es la respuesta sin datos de tarjeta; $orderRef es el id del
 * pedido que se envió a la pasarela como referencia (para ubicarlo desde el webhook).
 */
final class GatewayResult
{
    public const STATUSES = ['created', 'pending', 'succeeded', 'failed', 'refunded', 'partially_refunded'];

    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly Money $amount,
        public readonly string $kind = 'charge',
        public readonly ?string $orderRef = null,
        public readonly ?string $method = null,
        public readonly ?string $cardBrand = null,
        public readonly ?string $cardLast4 = null,
        public readonly ?string $message = null,
        public readonly array $raw = [],
    ) {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Estado de pago desconocido: {$status}");
        }
        if (! in_array($kind, ['charge', 'refund', 'chargeback'], true)) {
            throw new \InvalidArgumentException("Tipo de transacción desconocido: {$kind}");
        }
    }
}
