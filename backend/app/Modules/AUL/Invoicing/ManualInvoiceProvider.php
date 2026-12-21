<?php

namespace App\Modules\AUL\Invoicing;

/**
 * Implementación manual de ElectronicInvoiceProvider (docs/09 §13 «implementación inicial manual»): mientras la empresa
 * vendedora no tenga un proveedor integrado, el sistema deja el comprobante «pendiente» con la serie y el correlativo que le
 * corresponden; la empresa lo emite fuera (en SUNAT o en su propio OSE) y lo registra con su serie, número y archivos
 * PDF, XML y CDR (POST /vta/sales-documents/{id}/manual y /files). Nada se envía desde aquí.
 */
final class ManualInvoiceProvider implements ElectronicInvoiceProvider
{
    public const NOTE = 'Emítelo fuera del sistema y regístralo aquí con su serie, número y archivos.';

    public function automatic(): bool
    {
        return false;
    }

    public function issueReceipt(object $document, array $issuer): InvoiceResult
    {
        return new InvoiceResult('pending', description: self::NOTE);
    }

    public function issueInvoice(object $document, array $issuer): InvoiceResult
    {
        return new InvoiceResult('pending', description: self::NOTE);
    }

    public function issueCreditNote(object $document, object $related, array $issuer): InvoiceResult
    {
        return new InvoiceResult('pending', description: self::NOTE);
    }

    /** El estado es el que registró la empresa al cargar el comprobante. */
    public function status(object $document, array $issuer): InvoiceResult
    {
        return new InvoiceResult($document->status, $document->provider_document_id,

            $document->sunat_response_code, $document->sunat_description, $document->hash_code);
    }

    public function voidInvoice(object $document, string $reason, array $issuer): InvoiceResult
    {
        return new InvoiceResult('voided', description: $reason ?: self::NOTE);
    }

    /** Los archivos se cargan a mano: no hay de dónde descargarlos. */
    public function download(object $document, array $issuer, string $kind): ?array
    {
        return null;
    }
}
