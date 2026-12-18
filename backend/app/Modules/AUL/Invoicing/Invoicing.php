<?php

namespace App\Modules\AUL\Invoicing;

use App\Core\Support\FieldCipher;
use App\Core\Support\Soles;
use App\Core\Tenancy\CompanyContext;
use App\Modules\AUL\VtaSales;
use App\Modules\DOC\FilesController;
use App\Modules\NOT\Notify;
use Brick\Money\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Comprobantes de la empresa vendedora (M-VTA RN-VTA-17, SCR-VTA-11), siempre con su RUC y sus series
 * (sales_document_series), nunca los de EscudoSST, y emitidos detrás de ElectronicInvoiceProvider:
 *  - al pagarse el pedido: boleta (comprador con DNI u otro documento) o factura (comprador con RUC);
 *  - al confirmarse un reembolso: nota de crédito ligada al comprobante original;
 *  - un solo estado, el de la ficha (M-VTA §9): pending → sent → accepted / rejected → voided (nunca retrocede); lo que SUNAT
 *    acepta con observaciones queda accepted con la observación en sunat_description;
 *  - un error de envío deja el comprobante pendiente con reintento automático (espera creciente) y manual;
 *  - el rechazo del proveedor avisa al administrador de ventas (Jefe SST) en la app y por correo.
 * Con el proveedor «manual» el comprobante queda pendiente con su serie y correlativo para que la empresa lo emita fuera
 * y lo registre con su número y archivos. Montos e impuestos: validar con el contador de la empresa.
 */
final class Invoicing
{
    public const TYPES = ['receipt' => 'Boleta', 'invoice' => 'Factura', 'credit_note' => 'Nota de crédito'];

    public const STATUS = ['pending' => 'Pendiente', 'sent' => 'Enviado', 'accepted' => 'Aceptado', 'rejected' => 'Rechazado', 'voided' => 'Anulado'];

    /** Orden de los estados: un resultado que llevaría a un estado anterior o igual no cambia nada. */
    private const STAGE = ['pending' => 0, 'sent' => 1, 'accepted' => 2, 'rejected' => 2, 'voided' => 3];

    public const ACCOUNTANT_NOTICE = 'Validar con el contador de la empresa el tratamiento del IGV de los cursos, las series y los casos de boleta y factura.';

    public static function provider(?string $code): ?ElectronicInvoiceProvider
    {
        $class = config('vta.einvoice_drivers', [])[(string) $code] ?? null;

        return $class ? app($class) : null;
    }

    /** @return array<string, string> proveedores disponibles para las series */
    public static function providers(): array
    {
        $out = [];
        foreach (array_keys(config('vta.einvoice_drivers', [])) as $code) {
            $out[$code] = match ($code) {
                'manual' => 'Manual (se emite fuera del sistema y se carga aquí)',
                'nubefact' => 'Nubefact (se envía solo a SUNAT)',
                default => $code,
            };
        }

        return $out;
    }

    /** Datos de la empresa vendedora (la empresa activa), nunca los de EscudoSST. */
    public static function issuer(): array
    {
        $c = DB::selectOne('select ruc, legal_name, trade_name, fiscal_address from companies where id = ?', [self::company()]);

        return ['ruc' => trim((string) $c?->ruc), 'legal_name' => $c?->legal_name, 'trade_name' => $c?->trade_name, 'address' => $c?->fiscal_address];
    }

    public static function series(string $type, ?string $for = null): ?object
    {
        return DB::selectOne("select * from sales_document_series where document_type = ? and coalesce(for_document_type, '') = ? and is_active and deleted_at is null limit 1 for update",
            [$type, (string) $for]);
    }

    /**
     * Pide el comprobante del pedido pagado al proveedor de la serie (boleta o factura según el comprador). Idempotente: si el
     * pedido ya tiene su comprobante (no anulado), lo devuelve.
     *
     * @return array{document: ?object, note: ?string}
     */
    public static function issueForOrder(string $orderId): array
    {
        $o = DB::selectOne('select * from orders where id = ? and deleted_at is null for update', [$orderId]);
        if (! $o || ! in_array($o->status, VtaSales::SOLD, true)) {
            return ['document' => null, 'note' => 'El pedido no está pagado.'];
        }
        if ($doc = DB::selectOne("select * from sales_documents where order_id = ? and document_type in ('receipt', 'invoice') and status <> 'voided' and deleted_at is null limit 1", [$o->id])) {
            return ['document' => $doc, 'note' => null];
        }
        $type = $o->billing_document_type === 'invoice' && $o->buyer_ruc ? 'invoice' : 'receipt';
        $s = self::series($type);
        if (! $s) {
            return ['document' => null, 'note' => 'Configura la serie de '.($type === 'invoice' ? 'facturas' : 'boletas').' de tu empresa en Comprobantes para emitir el comprobante.'];
        }
        [$docType, $docNumber, $name, $address] = $type === 'invoice'
            ? ['RUC', (string) $o->buyer_ruc, (string) $o->buyer_legal_name, $o->buyer_fiscal_address]
            : [in_array($o->buyer_document_type, ['DNI', 'CE', 'RUC', 'PASSPORT'], true) ? $o->buyer_document_type : 'OTHER', (string) $o->buyer_document_number, (string) $o->buyer_name, null];
        $lines = array_map(fn ($i) => ['description' => $i->description, 'quantity' => (int) $i->quantity, 'unit_price' => (float) $i->unit_price, 'discount' => (float) $i->discount_amount,
            'taxable_amount' => (float) $i->subtotal, 'igv_amount' => (float) $i->igv_amount, 'total' => (float) $i->total],
            DB::select('select * from order_items where order_id = ? and deleted_at is null order by created_at', [$o->id]));
        $doc = self::insert($s, $o, $type, null, $docType, $docNumber, $name, $address, Soles::of($o->subtotal), Soles::of($o->igv_total), Soles::of($o->total), $lines);

        return ['document' => self::send($doc), 'note' => null];
    }

    /**
     * Nota de crédito de un reembolso confirmado, ligada al comprobante original del pedido (RN-VTA-17).
     *
     * @return array{document: ?object, note: ?string}
     */
    public static function creditNote(string $orderId, Money $amount, string $reason): array
    {
        $o = DB::selectOne('select * from orders where id = ? and deleted_at is null', [$orderId]);
        $rel = $o ? DB::selectOne("select * from sales_documents where order_id = ? and document_type in ('receipt', 'invoice') and status <> 'voided' and deleted_at is null limit 1", [$o->id]) : null;
        if (! $rel) {
            return ['document' => null, 'note' => 'El pedido no tiene comprobante: no hay a qué ligar la nota de crédito.'];
        }
        $s = self::series('credit_note', $rel->document_type);
        if (! $s) {
            return ['document' => null, 'note' => 'Configura la serie de notas de crédito de '.($rel->document_type === 'invoice' ? 'facturas' : 'boletas').' en Comprobantes.'];
        }
        // La parte gravada guarda la proporción del comprobante original; el IGV es la diferencia (cuadra al céntimo).
        $amount = Soles::min($amount, Soles::of($rel->total));
        $taxable = Soles::proportion($amount, Soles::of($rel->taxable_amount), Soles::of($rel->total));
        $igv = $amount->minus($taxable);
        $doc = self::insert($s, $o, 'credit_note', $rel->id, $rel->customer_document_type, null, $rel->customer_name, $rel->customer_address, $taxable, $igv, $amount,
            [['description' => 'Reembolso: '.mb_substr(trim($reason), 0, 200), 'quantity' => 1, 'unit_price' => Soles::num($amount), 'taxable_amount' => Soles::num($taxable),
                'igv_amount' => Soles::num($igv), 'total' => Soles::num($amount)]],
            $rel->customer_document_number);

        return ['document' => self::send($doc), 'note' => null];
    }

    /** Envía el comprobante a su proveedor. Un error de envío lo deja pendiente con reintento (espera creciente). */
    public static function send(object $doc): object
    {
        $p = self::provider($doc->provider);
        if (! $p) {
            DB::update('update sales_documents set last_error = ?, updated_at = now() where id = ?', ["El proveedor «{$doc->provider}» no está integrado: regístralo a mano.", $doc->id]);

            return self::find($doc->id);
        }
        try {
            $issuer = self::issuer();
            $r = match ($doc->document_type) {
                'invoice' => $p->issueInvoice($doc, $issuer),
                'credit_note' => $p->issueCreditNote($doc, self::find((string) $doc->related_document_id), $issuer),
                default => $p->issueReceipt($doc, $issuer),
            };
        } catch (Throwable $e) {
            $n = (int) $doc->retry_count + 1;
            DB::update('update sales_documents set retry_count = ?, next_retry_at = now() + make_interval(mins => ?), last_error = ?, updated_at = now() where id = ?',
                [$n, min(1440, 5 * 2 ** min($n - 1, 9)), 'Error de envío: '.mb_substr($e->getMessage(), 0, 250), $doc->id]);

            return self::find($doc->id);
        }
        DB::update('update sales_documents set next_retry_at = null, last_error = null, updated_at = now() where id = ?', [$doc->id]);

        return self::apply(self::find($doc->id), $r);
    }

    /** Consulta el estado en el proveedor y lo aplica. */
    public static function refresh(object $doc): object
    {
        $p = self::provider($doc->provider);
        if (! $p) {
            return $doc;
        }
        try {
            return self::apply($doc, $p->status($doc, self::issuer()));
        } catch (Throwable $e) {
            DB::update('update sales_documents set last_error = ?, updated_at = now() where id = ?', ['No se pudo consultar el estado: '.mb_substr($e->getMessage(), 0, 250), $doc->id]);

            return self::find($doc->id);
        }
    }

    /** Aplica la respuesta del proveedor respetando el orden de los estados; el rechazo avisa al administrador de ventas. */
    public static function apply(object $doc, InvoiceResult $r): object
    {
        $from = self::STAGE[$doc->status] ?? 0;
        $to = self::STAGE[$r->status];
        if ($to <= $from) {
            DB::update('update sales_documents set provider_document_id = coalesce(provider_document_id, ?), updated_at = now() where id = ?', [$r->providerDocumentId, $doc->id]);

            return self::find($doc->id);
        }
        DB::update(
            "update sales_documents set status = ?, provider_document_id = coalesce(?, provider_document_id), sunat_response_code = coalesce(?, sunat_response_code),
                    sunat_description = coalesce(?, sunat_description), hash_code = coalesce(?, hash_code),
                    sent_at = coalesce(sent_at, now()), accepted_at = case when ? = 'accepted' then coalesce(accepted_at, now()) else accepted_at end, updated_at = now()
              where id = ?",
            [$r->status, $r->providerDocumentId, $r->responseCode, $r->description, $r->hash, $r->status, $doc->id]);
        $doc = self::find($doc->id);
        if ($r->status === 'rejected') {
            self::rejected($doc);
        }
        if ($r->status === 'accepted' && ($p = self::provider($doc->provider)) && $p->automatic()) {
            foreach (['pdf', 'xml', 'cdr'] as $kind) {
                try {
                    self::fetch($doc, $kind);
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $doc = self::find($doc->id);
        }

        return $doc;
    }

    /** Reintento automático de los comprobantes con error de envío cuya espera ya pasó (lo corre la conciliación). */
    public static function retryDue(): int
    {
        $n = 0;
        foreach (DB::select("select * from sales_documents where status = 'pending' and last_error is not null and next_retry_at is not null and next_retry_at <= now()
                               and deleted_at is null order by next_retry_at limit 50") as $d) {
            self::send($d);
            $n++;
        }

        return $n;
    }

    /** Archivo del comprobante: el guardado o, si falta, el que entrega el proveedor (se guarda). */
    public static function fetch(object $doc, string $kind): ?string
    {
        $col = $kind.'_file_id';
        if ($doc->{$col}) {
            return $doc->{$col};
        }
        $p = self::provider($doc->provider);
        $f = $p?->download($doc, self::issuer(), $kind);
        if (! $f) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'vta');
        file_put_contents($tmp, $f['content']);
        try {
            $id = self::store(new UploadedFile($tmp, $f['name'], $f['mime'], null, true), $f['mime'], pathinfo($f['name'], PATHINFO_EXTENSION) ?: $kind, $doc->id);
        } finally {
            @unlink($tmp);
        }
        DB::update("update sales_documents set {$col} = ?, updated_at = now() where id = ?", [$id, $doc->id]);

        return $id;
    }

    public static function store(UploadedFile $file, string $mime, string $ext, string $docId): string
    {
        return FilesController::put($file, $mime, $ext, 'VTA', 'sales_documents', $docId);
    }

    public static function find(string $id): object
    {
        return DB::selectOne('select * from sales_documents where id = ?', [$id]);
    }

    /** M-VTA §10 «Comprobante rechazado por el proveedor» → administrador de ventas (Jefe SST), app y correo. */
    public static function rejected(object $doc): void
    {
        try {
            $o = DB::selectOne('select order_number from orders where id = ?', [$doc->order_id]);
            Notify::users(Notify::roles(['sst_manager']), 'vta.document_rejected', 'VTA', $doc->id, 'Comprobante rechazado por el proveedor',
                self::TYPES[$doc->document_type]." {$doc->series}-{$doc->number} del pedido {$o?->order_number}: ".($doc->sunat_description ?: 'rechazado').'. Revísalo y vuelve a emitirlo.',
                '/m/vta', 'high', 'vta.document_rejected:'.$doc->id, self::company(), true);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function insert(object $s, object $o, string $type, ?string $related, string $custType, ?string $custNumber, string $name, ?string $address,
        Money $taxable, Money $igv, Money $total, array $lines, ?string $encryptedNumber = null): object
    {
        do {
            $n = (int) DB::selectOne('update sales_document_series set next_number = next_number + 1, updated_at = now() where id = ? returning next_number - 1 as n', [$s->id])->n;
        } while (DB::selectOne('select 1 as ok from sales_documents where document_type = ? and series = ? and number = ? and deleted_at is null', [$type, $s->series, $n]));
        $me = auth()->id() ? (string) auth()->id() : null;

        return DB::selectOne(
            "insert into sales_documents (company_id, order_id, document_type, series, number, issue_date, related_document_id, customer_document_type, customer_document_number,
                customer_name, customer_address, taxable_amount, igv_amount, total, lines, provider, status, created_by, updated_by)
             values (?, ?, ?, ?, ?, (now() at time zone 'America/Lima')::date, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, 'pending', ?, ?) returning *",

            [$o->company_id, $o->id, $type, $s->series, $n, $related, $custType, $encryptedNumber ?? FieldCipher::encrypt(strtoupper($custNumber)), mb_substr($name, 0, 200), $address,
                Soles::str($taxable), Soles::str($igv), Soles::str($total), json_encode($lines, JSON_UNESCAPED_UNICODE), $s->provider, $me, $me]);
    }

    private static function company(): string
    {
        return app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId
            : (string) DB::selectOne("select nullif(current_setting('app.company_id', true), '') as v")->v;
    }
}
