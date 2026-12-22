<?php

namespace App\Modules\AUL\Invoicing;

use App\Core\Support\FieldCipher;
use App\Core\Support\SafeHttp;
use App\Core\Support\Soles;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Comprobantes electrónicos con Nubefact (API JSON, docs/09 §13). Cada empresa vendedora usa su propia cuenta: la «ruta»
 * que le da Nubefact (https://api.nubefact.com/api/v1/…) y su token, guardados en einvoice_accounts (token cifrado).
 *
 * Preparado pero apagado: solo se ofrece cuando el servidor tiene VTA_NUBEFACT_ENABLED=1 (config/vta.php). Hasta entonces
 * los comprobantes se emiten a mano (ManualInvoiceProvider). Antes de habilitarlo: probar en el ambiente demo de Nubefact
 * y validar con el contador el IGV de los cursos y los códigos de nota de crédito (catálogo 09 de SUNAT).
 *
 * Un error de red o de Nubefact lanza excepción: el comprobante queda pendiente y se reintenta (Invoicing::send).
 */
final class NubefactInvoiceProvider implements ElectronicInvoiceProvider
{
    /** Tipo de comprobante de Nubefact: 1 factura, 2 boleta, 3 nota de crédito. */
    private const TYPE = ['invoice' => 1, 'receipt' => 2, 'credit_note' => 3];

    /** Documento del cliente (catálogo 06 de SUNAT): 6 RUC, 1 DNI, 4 carné de extranjería, 7 pasaporte, «-» varios. */
    private const DOC = ['RUC' => '6', 'DNI' => '1', 'CE' => '4', 'PASSPORT' => '7'];

    public function automatic(): bool
    {
        return true;
    }

    public function issueReceipt(object $document, array $issuer): InvoiceResult
    {
        return $this->generate($document, null, $issuer);
    }

    public function issueInvoice(object $document, array $issuer): InvoiceResult
    {
        return $this->generate($document, null, $issuer);
    }

    public function issueCreditNote(object $document, object $related, array $issuer): InvoiceResult
    {
        return $this->generate($document, $related, $issuer);
    }

    public function status(object $document, array $issuer): InvoiceResult
    {
        return $this->result($this->call(['operacion' => 'consultar_comprobante', 'tipo_de_comprobante' => self::TYPE[$document->document_type],
            'serie' => $document->series, 'numero' => (int) $document->number], $issuer));
    }

    public function voidInvoice(object $document, string $reason, array $issuer): InvoiceResult
    {
        return $this->result($this->call([
            'operacion' => 'generar_anulacion',
            'tipo_de_comprobante' => self::TYPE[$document->document_type],
            'serie' => $document->series,
            'numero' => (int) $document->number,
            'motivo' => mb_substr(trim($reason) ?: 'Anulación de comprobante', 0, 100),
            'codigo_unico' => '',
        ], $issuer));
    }

    public function download(object $document, array $issuer, string $kind): ?array
    {
        $r = $this->call(['operacion' => 'consultar_comprobante', 'tipo_de_comprobante' => self::TYPE[$document->document_type],
            'serie' => $document->series, 'numero' => (int) $document->number], $issuer);
        $url = (string) ($r['enlace_del_'.$kind] ?? '');
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            return null;
        }
        try {
            $res = SafeHttp::for($url)->get($url);
        } catch (RuntimeException) {
            return null;
        }
        if (! $res->successful()) {
            return null;
        }
        // Solo se guarda si de verdad es el archivo pedido (PDF, XML o ZIP del CDR).
        $head = substr(ltrim($res->body()), 0, 5);
        if (! ['pdf' => $head === '%PDF-', 'xml' => str_starts_with($head, '<'), 'cdr' => str_starts_with($head, 'PK')][$kind]) {
            return null;
        }
        $mime = ['pdf' => 'application/pdf', 'xml' => 'application/xml', 'cdr' => 'application/zip'][$kind];
        $ext = ['pdf' => 'pdf', 'xml' => 'xml', 'cdr' => 'zip'][$kind];

        return ['content' => $res->body(), 'mime' => $mime, 'name' => "{$document->series}-{$document->number}.{$ext}"];
    }

    /** Cuerpo de «generar_comprobante» con los datos ya guardados del comprobante (montos en soles, IGV 18 %). */
    public function payload(object $d, ?object $related): array
    {
        try {
            $number = FieldCipher::decrypt((string) $d->customer_document_number);
        } catch (Throwable) {
            $number = (string) $d->customer_document_number;
        }
        $docType = self::DOC[$d->customer_document_type] ?? '-';
        $items = [];
        foreach (json_decode((string) $d->lines, true) ?: [] as $i => $l) {
            $qty = max(1, (int) ($l['quantity'] ?? 1));
            $total = Soles::of($l['total'] ?? 0);
            $taxable = Soles::of($l['taxable_amount'] ?? 0);
            $items[] = [
                'unidad_de_medida' => 'ZZ',   // servicio
                'codigo' => 'CUR'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                'descripcion' => mb_substr((string) ($l['description'] ?? 'Curso'), 0, 250),
                'cantidad' => $qty,
                // Nubefact pide el unitario con hasta 10 decimales: división exacta, el número solo para el JSON.
                'valor_unitario' => $taxable->getAmount()->dividedBy($qty, 10, RoundingMode::HALF_UP)->toFloat(),
                'precio_unitario' => $total->getAmount()->dividedBy($qty, 10, RoundingMode::HALF_UP)->toFloat(),
                'descuento' => '',
                'subtotal' => Soles::num($taxable),
                'tipo_de_igv' => 1,   // gravado, operación onerosa
                'igv' => Soles::num(Soles::of($l['igv_amount'] ?? 0)),
                'total' => Soles::num($total),
                'anticipo_regularizacion' => false,
            ];
        }
        $p = [
            'operacion' => 'generar_comprobante',
            'tipo_de_comprobante' => self::TYPE[$d->document_type],
            'serie' => $d->series,
            'numero' => (int) $d->number,
            'sunat_transaction' => 1,
            'cliente_tipo_de_documento' => $docType,
            'cliente_numero_de_documento' => $docType === '-' ? '-' : $number,
            'cliente_denominacion' => (string) $d->customer_name,
            'cliente_direccion' => (string) ($d->customer_address ?? ''),
            'cliente_email' => '',
            'fecha_de_emision' => date('d-m-Y', strtotime((string) $d->issue_date)),
            'moneda' => 1,   // soles
            'porcentaje_de_igv' => 18.00,
            'total_gravada' => Soles::num(Soles::of($d->taxable_amount)),
            'total_igv' => Soles::num(Soles::of($d->igv_amount)),
            'total' => Soles::num(Soles::of($d->total)),
            'enviar_automaticamente_a_la_sunat' => true,
            'enviar_automaticamente_al_cliente' => false,
            'items' => $items,
        ];
        if ($related) {
            // 06 devolución total; 09 disminución en el valor (reembolso parcial). Validar con el contador.
            $full = Soles::of($d->total)->isEqualTo(Soles::of($related->total));
            $p += [
                'documento_que_se_modifica_tipo' => self::TYPE[$related->document_type],
                'documento_que_se_modifica_serie' => $related->series,
                'documento_que_se_modifica_numero' => (int) $related->number,
                'tipo_de_nota_de_credito' => $full ? 6 : 9,
            ];
        }

        return $p;
    }

    private function generate(object $document, ?object $related, array $issuer = []): InvoiceResult
    {
        return $this->result($this->call($this->payload($document, $related), $issuer));
    }

    /** Respuesta de Nubefact → estado: aceptada por SUNAT, rechazada (código 2000-3999) o enviada (en proceso). */
    private function result(array $r): InvoiceResult
    {
        $code = isset($r['sunat_responsecode']) && $r['sunat_responsecode'] !== '' ? (string) $r['sunat_responsecode'] : null;
        $desc = trim(implode(' ', array_filter([(string) ($r['sunat_description'] ?? ''), (string) ($r['sunat_note'] ?? ''), (string) ($r['sunat_soap_error'] ?? '')])));
        $status = match (true) {
            ($r['anulado'] ?? false) === true => 'voided',
            ($r['aceptada_por_sunat'] ?? false) === true => 'accepted',
            $code !== null && ctype_digit($code) && (int) $code >= 2000 && (int) $code < 4000 => 'rejected',
            default => 'sent',
        };

        return new InvoiceResult($status, isset($r['enlace']) ? (string) $r['enlace'] : null, $code, $desc !== '' ? $desc : null, $r['codigo_hash'] ?? null);
    }

    private function call(array $body, array $issuer = []): array
    {
        $apiUrl = trim((string) ($issuer['api_url'] ?? ''));
        $token = trim((string) ($issuer['token'] ?? ''));
        if ($apiUrl === '' || $token === '') {
            $acc = DB::selectOne('select api_url, token_enc from einvoice_accounts');
            if (! $acc || ! $acc->api_url || ! $acc->token_enc) {
                throw new RuntimeException('Falta la ruta o el token de Nubefact en Comprobantes.');
            }
            $apiUrl = (string) $acc->api_url;
            $token = FieldCipher::decrypt($acc->token_enc);
        }
        $res = SafeHttp::for($apiUrl)->acceptJson()
            ->withHeaders(['Authorization' => 'Token token="'.$token.'"'])
            ->post($apiUrl, $body);
        $json = $res->json() ?: [];
        if (! $res->successful() || isset($json['errors'])) {
            $detail = is_string($json['errors'] ?? null) ? $json['errors'] : 'HTTP '.$res->status();   // nunca el cuerpo crudo de la respuesta
            throw new RuntimeException('Nubefact: '.mb_substr($detail, 0, 300));
        }

        return $json;
    }
}
