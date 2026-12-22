<?php

namespace App\Modules\SUS\Services;

use App\Core\Http\ApiProblem;
use App\Core\Support\Providers;
use App\Core\Support\Soles;
use App\Modules\AUL\Invoicing\ElectronicInvoiceProvider;
use App\Modules\AUL\Invoicing\InvoiceResult;
use App\Modules\AUL\Invoicing\ManualInvoiceProvider;
use App\Modules\AUL\Invoicing\NubefactInvoiceProvider;
use Brick\Math\RoundingMode;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Facturación electrónica de suscripciones EscudoSST (M-SUS RN-SUS-06 / SCR-SUS-04).
 *
 * Pasa por la misma interfaz ElectronicInvoiceProvider que usa M-VTA:
 * - Por defecto (proveedor «einvoice» apagado / modo manual): usa ManualInvoiceProvider; las facturas quedan en
 *   sunat_status = 'pending' sin enviar nada fuera.
 * - Cuando la dueña pega su RUC, series, ruta API y token de Nubefact y lo pasa a «Activo» en Proveedores y claves:
 *   emite, consulta y anula ante SUNAT/OSE actualizando los estados del comprobante (emitida → aceptada/rechazada → anulada).
 */
class SubscriptionInvoicingService
{
    public function __construct(private readonly AccountsService $accounts) {}

    public function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    public function isLive(): bool
    {
        $p = Providers::get('einvoice');

        return $p['live'] && $p['provider'] === 'nubefact';
    }

    public function provider(): ElectronicInvoiceProvider
    {
        return $this->isLive() ? new NubefactInvoiceProvider : new ManualInvoiceProvider;
    }

    /** Emite automáticamente tras registrar un pago solo si el proveedor OSE está encendido; nunca rompe el cobro. */
    public function emitIfLive(string $invoiceId, string $actor): void
    {
        if (! $this->isLive()) {
            return;
        }
        try {
            $this->emit($invoiceId, $actor);
        } catch (\Throwable $e) {
            Log::warning('SUS OSE emit deferred after payment', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
        }
    }

    /** Emite (o reintenta) una factura/boleta de suscripción a través de ElectronicInvoiceProvider. */
    public function emit(string $invoiceId, string $actor): object
    {
        $inv = $this->findInvoice($invoiceId);
        if ($inv->status === 'voided') {
            throw new ApiProblem(409, 'conflict', 'Comprobante anulado', 'Un comprobante anulado no se vuelve a emitir.');
        }
        if ($inv->sunat_status === 'accepted') {
            throw new ApiProblem(409, 'conflict', 'Ya aceptado por SUNAT', 'Este comprobante ya fue aceptado por SUNAT.');
        }
        $provider = $this->provider();
        if (! $provider->automatic()) {
            throw new ApiProblem(409, 'not_configured', 'Facturación electrónica en modo manual',
                'El proveedor OSE está apagado. Cuando tengas tu cuenta de Nubefact, enciéndelo en Panel › Proveedores y claves.');
        }

        $issuer = $this->issuerConfig();
        $inv = $this->ensureNumberedAndTaxed($inv, $issuer);
        $doc = $this->toProviderDocument($inv);
        $result = $inv->document_type === 'receipt'
            ? $provider->issueReceipt($doc, $issuer)
            : $provider->issueInvoice($doc, $issuer);

        return $this->applyResult($inv, $result, 'invoice_emitted_ose', $actor);
    }

    /** Consulta en el OSE el estado actual de SUNAT del comprobante ya numerado. */
    public function sync(string $invoiceId, string $actor): object
    {
        $inv = $this->findInvoice($invoiceId);
        $provider = $this->provider();
        if (! $provider->automatic()) {
            throw new ApiProblem(409, 'not_configured', 'Facturación electrónica en modo manual',
                'El proveedor OSE está apagado. Enciéndelo en Panel › Proveedores y claves para consultar SUNAT.');
        }
        if (! $inv->series || ! $inv->number) {
            throw new ApiProblem(409, 'conflict', 'Comprobante sin numeración', 'Primero emite el comprobante al OSE para asignarle serie y número.');
        }

        $result = $provider->status($this->toProviderDocument($inv), $this->issuerConfig());

        return $this->applyResult($inv, $result, 'invoice_synced_ose', $actor);
    }

    /** Anula el comprobante: en modo manual lo marca anulado directo; con OSE activo comunica la baja ante SUNAT. */
    public function void(string $invoiceId, string $reason, string $actor): object
    {
        $inv = $this->findInvoice($invoiceId);
        if ($inv->status === 'voided') {
            throw new ApiProblem(409, 'conflict', 'Ya está anulado', 'Este comprobante ya fue anulado.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Indica el motivo de la anulación.', ['errors' => ['reason' => ['Indica el motivo de la anulación (mínimo 3 caracteres).']]]);
        }

        $provider = $this->provider();
        $result = null;
        if ($provider->automatic() && $inv->series && $inv->number && in_array($inv->sunat_status, ['accepted', 'observed'], true)) {
            $result = $provider->voidInvoice($this->toProviderDocument($inv), $reason, $this->issuerConfig());
        } else {
            $result = (new ManualInvoiceProvider)->voidInvoice($this->toProviderDocument($inv), $reason, []);
        }

        $sunatStatus = $inv->sunat_status === 'pending' ? 'not_applicable' : $inv->sunat_status;
        $this->db()->update(
            "update invoices set status = 'voided', sunat_status = ?, sunat_ticket = coalesce(?, sunat_ticket), updated_by = ?, updated_at = now() where id = ?",
            [$sunatStatus, $result->hash ?: $result->providerDocumentId, $actor, $inv->id]
        );
        $this->accounts->audit($actor, 'invoice_voided_ose', 'invoices', $inv->id, [
            'series' => $inv->series,
            'number' => $inv->number,
            'reason' => $reason,
            'automatic' => $provider->automatic(),
            'sunat_code' => $result->responseCode,
            'sunat_description' => $result->description,
        ], $reason);

        return $this->findInvoice($inv->id);
    }

    private function findInvoice(string $id): object
    {
        if (! Str::isUuid($id)) {
            throw ApiProblem::notFound('El comprobante no existe.');
        }

        return $this->db()->selectOne('select * from invoices where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('El comprobante no existe.');
    }

    /** @return array{ruc: string, series_invoice: string, series_receipt: string, api_url: string, token: string} */
    private function issuerConfig(): array
    {
        $p = Providers::get('einvoice');

        return [
            'ruc' => trim((string) ($p['settings']['ruc'] ?? '')),
            'series_invoice' => strtoupper(trim((string) ($p['settings']['series_invoice'] ?? 'F001'))) ?: 'F001',
            'series_receipt' => strtoupper(trim((string) ($p['settings']['series_receipt'] ?? 'B001'))) ?: 'B001',
            'api_url' => trim((string) ($p['settings']['api_url'] ?? '')),
            'token' => trim((string) ($p['secrets']['token'] ?? '')),
        ];
    }

    /** Asigna serie/correlativo y desglose exacto de IGV (18 %) antes de enviar al OSE. */
    private function ensureNumberedAndTaxed(object $inv, array $issuer): object
    {
        return $this->db()->transaction(function () use ($inv, $issuer) {
            $row = $this->db()->selectOne('select * from invoices where id = ? for update', [$inv->id]);
            $series = $row->series ?: ($row->document_type === 'receipt' ? $issuer['series_receipt'] : $issuer['series_invoice']);
            $number = $row->number;
            if (! $number) {
                // Un correlativo por serie a la vez: dos emisiones simultáneas no toman el mismo número (SUNAT lo rechaza).
                $this->db()->select('select pg_advisory_xact_lock(hashtext(?))', ['invoices_number:'.$series]);
                $max = (int) ($this->db()->selectOne('select coalesce(max(number), 0) as n from invoices where series = ?', [$series])->n ?? 0);
                $number = $max + 1;
            }
            $total = Soles::of((string) $row->total);
            $tax = Soles::of((string) $row->tax);
            $subtotal = Soles::of((string) $row->subtotal);
            if ($tax->isZero() && $total->isPositive()) {
                $subtotal = $total->dividedBy('1.18', RoundingMode::HALF_UP);
                $tax = $total->minus($subtotal);
            }
            $status = $row->status === 'draft' ? 'issued' : $row->status;
            $this->db()->update(
                'update invoices set series = ?, number = ?, subtotal = ?, tax = ?, status = ?, updated_at = now() where id = ?',
                [$series, $number, Soles::str($subtotal), Soles::str($tax), $status, $row->id]
            );

            return $this->db()->selectOne('select * from invoices where id = ?', [$row->id]);
        });
    }

    /** Adapta la fila de invoices (SUS) al formato esperado por ElectronicInvoiceProvider (compartido con M-VTA). */
    private function toProviderDocument(object $inv): object
    {
        $total = Soles::of((string) $inv->total);
        $taxable = Soles::of((string) $inv->subtotal);
        $igv = Soles::of((string) $inv->tax);
        $rawLines = json_decode((string) ($inv->lines ?? '[]'), true) ?: [];
        $desc = $rawLines[0]['description'] ?? 'Suscripción EscudoSST';
        $lines = [[
            'description' => $desc,
            'quantity' => 1,
            'taxable_amount' => Soles::str($taxable),
            'igv_amount' => Soles::str($igv),
            'total' => Soles::str($total),
        ]];
        $taxId = preg_replace('/\D/', '', (string) ($inv->customer_tax_id ?? ''));
        $docType = strlen($taxId) === 11 ? 'RUC' : (strlen($taxId) === 8 ? 'DNI' : 'OTHER');

        return (object) [
            'document_type' => $inv->document_type,
            'series' => $inv->series,
            'number' => $inv->number,
            'issue_date' => $inv->issue_on ?: now('America/Lima')->toDateString(),
            'customer_document_type' => $docType,
            'customer_document_number' => $taxId !== '' ? $taxId : '-',
            'customer_name' => $inv->customer_name ?: 'Cliente EscudoSST',
            'customer_address' => '',
            'taxable_amount' => Soles::str($taxable),
            'igv_amount' => Soles::str($igv),
            'total' => Soles::str($total),
            'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE),
            'status' => $inv->sunat_status,
            'provider_document_id' => $inv->pdf_file_key,
            'sunat_response_code' => null,
            'sunat_description' => null,
            'hash_code' => $inv->sunat_ticket,
        ];
    }

    private function applyResult(object $inv, InvoiceResult $result, string $action, string $actor): object
    {
        $sunatStatus = match ($result->status) {
            'accepted' => 'accepted',
            'rejected' => 'rejected',
            'voided' => $inv->sunat_status === 'pending' ? 'not_applicable' : $inv->sunat_status,
            default => 'pending',
        };
        $status = $result->status === 'voided' ? 'voided' : ($inv->status === 'draft' ? 'issued' : $inv->status);
        $this->db()->update(
            'update invoices set status = ?, sunat_status = ?, sunat_ticket = coalesce(?, sunat_ticket), pdf_file_key = coalesce(?, pdf_file_key), updated_by = ?, updated_at = now() where id = ?',
            [$status, $sunatStatus, $result->hash ?: $result->responseCode, $result->providerDocumentId, $actor, $inv->id]
        );
        $this->accounts->audit($actor, $action, 'invoices', $inv->id, [
            'series' => $inv->series,
            'number' => $inv->number,
            'status' => $status,
            'sunat_status' => $sunatStatus,
            'sunat_code' => $result->responseCode,
            'sunat_description' => $result->description,
        ]);

        return $this->findInvoice($inv->id);
    }
}
