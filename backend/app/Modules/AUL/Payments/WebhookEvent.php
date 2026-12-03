<?php

namespace App\Modules\AUL\Payments;

/** Evento recibido por el webhook de la pasarela: su id externo (idempotencia, RN-VTA-07) y el cargo o reembolso que informa. */
final class WebhookEvent
{
    public function __construct(
        public readonly string $eventId,
        public readonly GatewayResult $result,
    ) {}
}
