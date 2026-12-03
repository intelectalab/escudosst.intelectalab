<?php

namespace App\Modules\AUL\Payments;

/**
 * Respuesta de la pasarela sobre un cargo o reembolso, ya traducida a los estados de payment_transactions
 * (pending, succeeded, failed, refunded, cancelled). $raw es la respuesta sin datos de tarjeta; $orderRef es el id del
 * pedido que se envió a la pasarela como referencia (para ubicarlo desde el webhook).
 */
final class GatewayResult
{
    public const STATUSES = ['pending', 'succeeded', 'failed', 'refunded', 'cancelled'];

    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly float $amount,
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
