<?php

namespace App\Modules\AUL\Invoicing;

/**
 * Respuesta del proveedor de comprobantes traducida al estado de sales_documents.status (M-VTA §9:
 * pending → sent → accepted / rejected → voided). Lo aceptado con observaciones se informa como accepted, con la
 * observación en $description.
 */
final class InvoiceResult
{
    public const STATUSES = ['pending', 'sent', 'accepted', 'rejected', 'voided'];


    public function __construct(
        public readonly string $status,
        public readonly ?string $providerDocumentId = null,
        public readonly ?string $responseCode = null,
        public readonly ?string $description = null,
        public readonly ?string $hash = null,
    ) {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Estado de comprobante desconocido: {$status}");
        }
    }
}
