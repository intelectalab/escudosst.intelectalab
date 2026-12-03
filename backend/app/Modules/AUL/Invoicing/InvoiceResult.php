<?php

namespace App\Modules\AUL\Invoicing;

/**
 * Respuesta del proveedor de comprobantes traducida a los estados de sales_documents.sunat_status
 * (pending → sent → accepted / observed / rejected → voided).
 */
final class InvoiceResult
{
    public const STATUSES = ['pending', 'sent', 'accepted', 'observed', 'rejected', 'voided'];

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
