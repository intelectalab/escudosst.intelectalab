<?php

namespace App\Modules\AUL\Invoicing;

/**
 * Contrato del proveedor de comprobantes electrónicos de la empresa vendedora (M-VTA RN-VTA-17, docs/09 §13). Proveedor
 * (OSE/PSE): por definir; mientras tanto se usa ManualInvoiceProvider (el comprobante se emite fuera y se carga aquí).
 * Cada proveedor se registra en config/vta.php (einvoice_drivers).
 *
 * $document es la fila de sales_documents ya numerada con la serie de la empresa vendedora; $issuer son los datos de la
 * empresa vendedora (ruc, legal_name, trade_name, address): nunca los de EscudoSST. Un error de envío (red, proveedor caído)
 * se informa lanzando una excepción: el comprobante queda «pendiente» y se reintenta.
 */
interface ElectronicInvoiceProvider
{
    /** ¿Envía por sí mismo al OSE? false = manual: el comprobante se emite fuera y se registra con sus archivos. */
    public function automatic(): bool;

    /** Emitir boleta (comprador con DNI u otro documento de identidad). */
    public function issueReceipt(object $document, array $issuer): InvoiceResult;

    /** Emitir factura (comprador con RUC). */
    public function issueInvoice(object $document, array $issuer): InvoiceResult;

    /** Emitir nota de crédito ligada al comprobante original ($related). */
    public function issueCreditNote(object $document, object $related, array $issuer): InvoiceResult;

    /** Consultar el estado del comprobante en el proveedor (enviado, aceptado, rechazado o anulado). */
    public function status(object $document, array $issuer): InvoiceResult;

    /** Comunicar la baja/anulación de un comprobante ante el OSE/SUNAT. */
    public function voidInvoice(object $document, string $reason, array $issuer): InvoiceResult;

    /**
     * Descargar el PDF, el XML o la constancia de recepción (CDR) del comprobante; null si el proveedor no lo tiene.
     * @param 'pdf'|'xml'|'cdr' $kind
     * @return array{content: string, mime: string, name: string}|null
     */
    public function download(object $document, array $issuer, string $kind): ?array;
}
