<?php

namespace App\Modules\AUL;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\Soles;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Invoicing\InvoiceResult;
use App\Modules\AUL\Invoicing\Invoicing;
use App\Modules\AUL\Payments\Gateways;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pasarela de pagos y comprobantes de la empresa vendedora (M-VTA):
 *  GET  /vta/gateway                        SCR-VTA-10: pasarelas configuradas (sin secretos), si están integradas y la URL del webhook
 *  PUT  /vta/gateway                        {provider, mode, name?, public_key?, merchant_id?, secret_key?, webhook_secret?, allowed_methods[], is_active}
 *                                           Las llaves secretas se cifran y la tabla guarda su referencia (RN-VTA-04). Solo se activa una
 *                                           pasarela integrada; el simulador «fake» solo en modo de pruebas.
 *  POST /vta/gateway/test {id}              prueba en el entorno de pruebas
 *  GET  /vta/einvoice                       SCR-VTA-11: RUC y series de la empresa, proveedor, comprobantes con estado de envío y aceptación,
 *                                           reintentos, archivos y pedidos pagados sin comprobante; aviso «validar con contador»
 *  POST /vta/einvoice/series                {document_type, for_document_type?, series, next_number, provider}
 *  PUT  /vta/einvoice/series/{id}           {is_active?, next_number?, provider?}
 *  POST /vta/orders/{id}/sales-document     pide el comprobante del pedido pagado al proveedor configurado
 *  POST /vta/sales-documents/manual         implementación manual: registra el comprobante emitido fuera {document_id? | order_id, document_type,
 *                                           related_document_id?, total?, series, number, issue_date, status (sent, accepted, rejected o voided), sunat_description?}
 *  POST /vta/sales-documents/{id}/files     {kind: pdf|xml|cdr, file} archivos del comprobante
 *  POST /vta/sales-documents/{id}/retry     reintento de envío; POST .../status consulta el estado en el proveedor
 *  GET  /vta/sales-documents/{id}/download/{kind}   {file_id} del PDF, XML o CDR (si falta, se descarga del proveedor)
 *  GET  /vta/reconciliation.xlsx?from&to    M-VTA §11 conciliación de pedidos pagados con la pasarela y con los comprobantes
 *  GET  /vta/refunds.xlsx?from&to           M-VTA §11 reembolsos y notas de crédito del periodo
 */
class VtaBillingController extends Controller
{
    private const METHODS = ['card' => 'Tarjeta', 'yape' => 'Yape (vía pasarela)', 'plin' => 'Plin (vía pasarela)', 'pagoefectivo' => 'PagoEfectivo', 'transfer' => 'Transferencia'];

    // ------------------------------------------------------------------ SCR-VTA-10 Pasarela

    public function gateway(): JsonResponse
    {
        $this->can('vta.payment_gateways.read');
        $rows = DB::select('select * from payment_gateways where deleted_at is null order by is_active desc, created_at');
        $active = Gateways::active();

        return response()->json(['data' => [
            'online_available' => (bool) $active,
            'notice' => $active ? null : 'El pago en línea aún no está disponible: no hay una pasarela conectada. Los pedidos se cobran con «Registrar pago» (pago manual).',
            'providers' => array_map(fn ($code, $label) => ['code' => $code, 'label' => $label, 'integrated' => Gateways::integrated($code), 'test_only' => $code === 'fake', 'prepared' => $code === 'culqi'],
                array_keys(Gateways::PROVIDERS), Gateways::PROVIDERS),
            'methods' => self::METHODS,
            'gateways' => array_map(function ($g) {
                $s = Gateways::secrets($g);

                return ['id' => $g->id, 'provider' => $g->provider, 'name' => $g->name, 'mode' => $g->mode, 'public_key' => $g->public_key, 'merchant_id' => $g->merchant_id,
                    'allowed_methods' => $this->arr($g->allowed_methods), 'is_active' => (bool) $g->is_active, 'integrated' => Gateways::integrated($g->provider),
                    'secret_key_set' => isset($s['secret_key']) ? '••••'.mb_substr($s['secret_key'], -4) : null,
                    'webhook_secret_set' => isset($s['webhook_secret']) ? '••••'.mb_substr($s['webhook_secret'], -4) : null,
                    'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/webhooks/payments/'.$g->id,
                    'last_tested_at' => $g->last_tested_at, 'last_test_status' => $g->last_test_status, 'last_webhook_at' => $g->last_webhook_at, 'last_error' => $g->last_error,
                    'invalid_signatures' => (int) $g->invalid_signature_count];
            }, $rows),
        ]]);
    }

    public function saveGateway(Request $request): JsonResponse
    {
        $d = $request->validate([
            'provider' => ['required', 'in:'.implode(',', array_keys(Gateways::PROVIDERS))],
            'mode' => ['required', 'in:test,production'],
            'name' => ['nullable', 'string', 'max:80'],
            'public_key' => ['nullable', 'string', 'max:200'],
            'merchant_id' => ['nullable', 'string', 'max:80'],
            'secret_key' => ['nullable', 'string', 'max:500'],
            'webhook_secret' => ['nullable', 'string', 'max:500'],
            'allowed_methods' => ['array'],
            'allowed_methods.*' => ['in:'.implode(',', array_keys(self::METHODS))],
            'is_active' => ['boolean'],
        ], ['provider.in' => 'Elige una pasarela de la lista.']);
        $cur = DB::selectOne('select * from payment_gateways where provider = ? and mode = ? and deleted_at is null', [$d['provider'], $d['mode']]);
        $this->can($cur ? 'vta.payment_gateways.update' : 'vta.payment_gateways.create');
        $fake = $d['provider'] === 'fake';
        if ($fake && $d['mode'] !== 'test') {
            $this->fail('mode', 'El simulador solo funciona en modo de pruebas: no cobra dinero real.');
        }
        $secrets = $cur ? Gateways::secrets($cur) : [];
        foreach (['secret_key', 'webhook_secret'] as $k) {
            if (trim((string) ($d[$k] ?? '')) !== '') {
                $secrets[$k] = trim($d[$k]);   // vacío = se conserva la anterior
            }
        }
        if ($fake) {
            $secrets['secret_key'] ??= 'fake-'.Str::random(24);
            $secrets['webhook_secret'] ??= Str::random(40);
        }
        $active = (bool) ($d['is_active'] ?? false);
        if ($active && ! Gateways::integrated($d['provider'])) {
            $this->fail('is_active', 'La pasarela «'.Gateways::PROVIDERS[$d['provider']].'» aún no está integrada en EscudoSST: guarda los datos; el pago en línea se activará cuando se integre. Mientras tanto, cobra con pago manual.');
        }
        if ($active && (empty($secrets['secret_key']) || empty($secrets['webhook_secret']))) {
            $this->fail('secret_key', 'Para activarla escribe la llave secreta y el secreto del webhook.');
        }
        $me = (string) auth()->id();
        $methods = '{'.implode(',', $d['allowed_methods'] ?? ['card']).'}';
        $enc = $secrets ? FieldCipher::encrypt(json_encode($secrets)) : null;
        $id = DB::transaction(function () use ($cur, $d, $active, $methods, $enc, $me, $fake) {
            if ($active) {
                DB::update('update payment_gateways set is_active = false, is_default = false, updated_at = now() where is_active and deleted_at is null and id is distinct from ?', [$cur?->id]);
            }
            $vals = [$d['name'] ?? ($fake ? 'Simulador de pruebas' : Gateways::PROVIDERS[$d['provider']]), $d['public_key'] ?? ($fake ? 'pk_fake_'.Str::lower(Str::random(12)) : null), $d['merchant_id'] ?? null,
                $methods, $enc, $active ? 'true' : 'false', $active ? 'true' : 'false', $me];
            if ($cur) {
                DB::update('update payment_gateways set name = ?, public_key = coalesce(?, public_key), merchant_id = ?, allowed_methods = ?::text[], secrets_enc = coalesce(?, secrets_enc),
                                   is_active = ?::boolean, is_default = ?::boolean, updated_by = ?, updated_at = now() where id = ?', array_merge($vals, [$cur->id]));

                return $cur->id;
            }

            return DB::selectOne(
                'insert into payment_gateways (company_id, provider, mode, name, public_key, merchant_id, allowed_methods, secrets_enc, is_active, is_default, updated_by,
                    secret_key_ref, webhook_secret_ref, created_by)
                 values (?, ?, ?, ?, ?, ?, ?::text[], ?, ?::boolean, ?::boolean, ?, ?, ?, ?) returning id',
                array_merge([app(CompanyContext::class)->companyId, $d['provider'], $d['mode']], $vals, [Gateways::ref('secret_key'), Gateways::ref('webhook_secret'), $me]))->id;
        });
        // En la bitácora: qué cambió, nunca las llaves.
        $this->audit('payment_gateways', $id, ['provider' => $d['provider'], 'mode' => $d['mode'], 'is_active' => $active,
            'secrets_changed' => array_keys(array_filter(['secret_key' => $d['secret_key'] ?? null, 'webhook_secret' => $d['webhook_secret'] ?? null]))]);

        return $this->gateway();
    }

    public function testGateway(Request $request): JsonResponse
    {
        $this->can('vta.payment_gateways.verify');
        $id = $request->validate(['id' => ['required', 'uuid']])['id'];
        $g = DB::selectOne('select * from payment_gateways where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('La pasarela no existe.');
        if ($g->mode !== 'test') {
            $this->fail('id', 'La prueba se hace en el entorno de pruebas: configura la pasarela en modo de pruebas.');
        }
        $driver = Gateways::driver($g->provider);
        if (! $driver) {
            return response()->json(['data' => ['ok' => null, 'message' => 'Esta pasarela aún no está integrada en EscudoSST: la prueba estará disponible cuando se integre.']]);
        }
        try {
            [$ok, $msg] = $driver->test($g, Gateways::secrets($g));
        } catch (\Throwable $e) {
            [$ok, $msg] = [false, 'No se pudo conectar: '.mb_substr($e->getMessage(), 0, 200)];
        }
        DB::update('update payment_gateways set last_tested_at = now(), last_test_status = ?, last_error = case when ? then null else ? end, updated_at = now() where id = ?',
            [$ok ? 'ok' : 'failed', $ok ? 'true' : 'false', $msg, $g->id]);

        return response()->json(['data' => ['ok' => $ok, 'message' => $msg]]);
    }

    // ------------------------------------------------------------------ SCR-VTA-11 Comprobantes

    public function einvoice(): JsonResponse
    {
        $this->can('vta.sales_documents.read');
        $docs = DB::select(
            'select d.id, d.order_id, o.order_number, d.document_type, d.series, d.number, d.issue_date, d.customer_name, d.total, d.provider, d.sunat_description,
                    d.status, d.retry_count, d.next_retry_at, d.last_error, d.sent_at, d.accepted_at, d.related_document_id,
                    (d.pdf_file_id is not null) as has_pdf, (d.xml_file_id is not null) as has_xml, (d.cdr_file_id is not null) as has_cdr
               from sales_documents d join orders o on o.id = d.order_id
              where d.deleted_at is null order by d.created_at desc limit 200');
        $missing = DB::select(
            "select o.id, o.order_number, o.paid_at, o.total, o.billing_document_type, coalesce(o.buyer_legal_name, o.buyer_name) as buyer from orders o
              where o.deleted_at is null and o.status in ('paid', 'fulfilled', 'partially_refunded', 'refunded')
                and not exists (select 1 from sales_documents d where d.order_id = o.id and d.document_type in ('receipt', 'invoice') and d.status <> 'voided' and d.deleted_at is null)
              order by o.paid_at desc limit 100");

        return response()->json(['data' => [
            'issuer' => Invoicing::issuer(), 'notice' => Invoicing::ACCOUNTANT_NOTICE, 'providers' => Invoicing::providers(),
            'series' => DB::select('select id, document_type, for_document_type, series, next_number, provider, is_active from sales_document_series where deleted_at is null order by document_type, for_document_type, series'),
            'documents' => array_map(fn ($d) => (array) $d + ['type_label' => Invoicing::TYPES[$d->document_type] ?? $d->document_type,
                'status_label' => Invoicing::STATUS[$d->status] ?? $d->status, 'manual' => ! (Invoicing::provider($d->provider)?->automatic() ?? false)], $docs),
            'orders_without_document' => $missing,
            'account' => $this->accountView(),
        ]]);
    }

    /** Cuenta de Nubefact de la empresa: la ruta y si hay token (nunca el token). */
    private function accountView(): array
    {
        $a = DB::selectOne('select provider, api_url, token_enc, updated_at from einvoice_accounts');

        return ['provider' => $a->provider ?? 'nubefact', 'api_url' => $a->api_url ?? null, 'token_set' => (bool) ($a?->token_enc), 'updated_at' => $a->updated_at ?? null,
            'enabled' => array_key_exists('nubefact', Invoicing::providers())];
    }

    /** PUT /vta/einvoice/account — guarda la ruta y el token de Nubefact (token vacío = se conserva el anterior). */
    public function saveAccount(Request $request): JsonResponse
    {
        $this->can('vta.sales_documents.update');
        $d = $request->validate([
            'api_url' => ['nullable', 'string', 'max:300', 'regex:#^https://[^\s]+$#'],
            'token' => ['nullable', 'string', 'max:300'],
        ], ['api_url.regex' => 'La ruta empieza con https:// (la copias de tu cuenta de Nubefact › API).']);
        $old = DB::selectOne('select token_enc from einvoice_accounts');
        $token = trim((string) ($d['token'] ?? '')) !== '' ? FieldCipher::encrypt(trim($d['token'])) : ($old->token_enc ?? null);
        DB::statement("insert into einvoice_accounts (company_id, provider, api_url, token_enc, updated_by) values (?, 'nubefact', ?, ?, ?)
                       on conflict (company_id) do update set api_url = excluded.api_url, token_enc = excluded.token_enc, updated_by = excluded.updated_by, updated_at = now()",
            [app(CompanyContext::class)->companyId, ($d['api_url'] ?? '') !== '' ? $d['api_url'] : null, $token, (string) auth()->id()]);

        return response()->json(['data' => $this->accountView()]);
    }

    public function saveSeries(Request $request): JsonResponse
    {
        $this->can('vta.sales_documents.create');
        $d = $request->validate([
            'document_type' => ['required', 'in:receipt,invoice,credit_note'],
            'for_document_type' => ['required_if:document_type,credit_note', 'nullable', 'in:receipt,invoice'],
            'series' => ['required', 'regex:/^[BFbf][A-Za-z0-9]{3}$/'],
            'next_number' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'provider' => ['nullable', 'in:'.implode(',', array_keys(Invoicing::providers()))],
        ], ['series.regex' => 'La serie tiene 4 caracteres y empieza con B (boletas) o F (facturas), por ejemplo B001 o F001.',
            'for_document_type.required_if' => 'Indica si la nota de crédito es de boletas o de facturas.']);
        $series = strtoupper($d['series']);
        $for = $d['document_type'] === 'credit_note' ? $d['for_document_type'] : null;
        $letter = ($for ?? $d['document_type']) === 'invoice' ? 'F' : 'B';
        if ($series[0] !== $letter) {
            $this->fail('series', $letter === 'F' ? 'Las series de facturas (y de sus notas de crédito) empiezan con F.' : 'Las series de boletas (y de sus notas de crédito) empiezan con B.');
        }
        if (DB::selectOne('select 1 as ok from sales_document_series where document_type = ? and series = ? and deleted_at is null', [$d['document_type'], $series])) {
            $this->fail('series', 'Esa serie ya está registrada.');
        }
        $me = (string) auth()->id();
        DB::transaction(function () use ($d, $for, $series, $me) {
            DB::update("update sales_document_series set is_active = false, updated_at = now() where document_type = ? and coalesce(for_document_type, '') = ? and is_active and deleted_at is null",
                [$d['document_type'], (string) $for]);
            DB::insert('insert into sales_document_series (company_id, document_type, for_document_type, series, next_number, provider, created_by, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?)',
                [app(CompanyContext::class)->companyId, $d['document_type'], $for, $series, $d['next_number'] ?? 1, $d['provider'] ?? 'manual', $me, $me]);
        });

        return $this->einvoice();
    }

    public function updateSeries(Request $request, string $id): JsonResponse
    {
        $this->can('vta.sales_documents.update');
        $d = $request->validate(['is_active' => ['boolean'], 'next_number' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'provider' => ['nullable', 'in:'.implode(',', array_keys(Invoicing::providers()))]]);
        $s = DB::selectOne('select * from sales_document_series where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('La serie no existe.');
        DB::transaction(function () use ($s, $d) {
            if (! empty($d['is_active'])) {
                DB::update("update sales_document_series set is_active = false, updated_at = now() where document_type = ? and coalesce(for_document_type, '') = ? and id <> ? and deleted_at is null",
                    [$s->document_type, (string) $s->for_document_type, $s->id]);
            }
            DB::update('update sales_document_series set is_active = coalesce(?::boolean, is_active), next_number = coalesce(?, next_number), provider = coalesce(?, provider),
                               updated_by = ?, updated_at = now() where id = ?',
                [array_key_exists('is_active', $d) ? ($d['is_active'] ? 'true' : 'false') : null, $d['next_number'] ?? null, $d['provider'] ?? null, (string) auth()->id(), $s->id]);
        });

        return $this->einvoice();
    }

    public function issue(string $id): JsonResponse
    {
        $this->can('vta.sales_documents.generate');
        $r = DB::transaction(fn () => Invoicing::issueForOrder($id));
        if (! $r['document']) {
            throw new ApiProblem(409, 'conflict', 'Sin comprobante', (string) $r['note']);
        }

        return response()->json(['data' => $this->doc($r['document'])], 201);
    }

    /** Implementación manual: el comprobante emitido fuera del sistema queda ligado al pedido con su serie, número y estado. */
    public function manual(Request $request): JsonResponse
    {
        $this->can('vta.sales_documents.create');
        $d = $request->validate([
            'document_id' => ['nullable', 'uuid'],
            'order_id' => ['required_without:document_id', 'nullable', 'uuid'],
            'document_type' => ['required_without:document_id', 'nullable', 'in:receipt,invoice,credit_note'],
            'related_document_id' => ['nullable', 'uuid'],
            'total' => ['nullable', 'numeric', 'gt:0'],
            'series' => ['required', 'regex:/^[BFbf][A-Za-z0-9]{3}$/'],
            'number' => ['required', 'integer', 'min:1', 'max:99999999'],
            'issue_date' => ['required', 'date', 'before_or_equal:today'],
            'status' => ['required', 'in:sent,accepted,rejected,voided'],
            'sunat_description' => ['nullable', 'string', 'max:300'],
        ], ['series.regex' => 'La serie tiene 4 caracteres y empieza con B o F, por ejemplo B001.', 'number.required' => 'Escribe el número del comprobante.',
            'status.required' => 'Indica el estado del comprobante en SUNAT.']);
        $series = strtoupper($d['series']);

        $doc = DB::transaction(function () use ($d, $series) {
            if (! empty($d['document_id'])) {
                $doc = DB::selectOne('select * from sales_documents where id = ? and deleted_at is null for update', [$d['document_id']]) ?? throw ApiProblem::notFound('El comprobante no existe.');
                if (in_array($doc->status, ['accepted', 'voided'], true)) {
                    throw new ApiProblem(409, 'conflict', 'Comprobante emitido', 'Este comprobante ya está registrado como emitido.');
                }
            } else {
                $doc = $this->newManual($d, $series);
            }
            $type = $doc->document_type;
            $rel = $doc->related_document_id ? DB::selectOne('select document_type from sales_documents where id = ?', [$doc->related_document_id]) : null;
            $letter = ($rel->document_type ?? $type) === 'invoice' ? 'F' : 'B';
            if ($series[0] !== $letter) {
                $this->fail('series', "La serie de este comprobante empieza con {$letter}.");
            }
            if (DB::selectOne('select 1 as ok from sales_documents where document_type = ? and series = ? and number = ? and id <> ? and deleted_at is null', [$type, $series, $d['number'], $doc->id])) {
                $this->fail('number', 'Ya hay un comprobante con esa serie y número.');
            }
            DB::update("update sales_documents set series = ?, number = ?, issue_date = ?, provider = 'manual', last_error = null, next_retry_at = null, updated_by = ?, updated_at = now() where id = ?",
                [$series, $d['number'], $d['issue_date'], (string) auth()->id(), $doc->id]);

            return Invoicing::apply(Invoicing::find($doc->id), new InvoiceResult($d['status'], description: $d['sunat_description'] ?? null));
        });
        $this->audit('sales_documents', $doc->id, ['manual' => true, 'series' => $doc->series, 'number' => $doc->number, 'status' => $doc->status]);

        return response()->json(['data' => $this->doc($doc)], 201);
    }

    public function upload(Request $request, string $id): JsonResponse
    {
        $this->can('vta.sales_documents.create');
        $d = $request->validate(['kind' => ['required', 'in:pdf,xml,cdr'], 'file' => ['required', 'file', 'max:5120']], ['file.required' => 'Elige el archivo.']);
        $doc = DB::selectOne('select * from sales_documents where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El comprobante no existe.');
        $file = $request->file('file');
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 512);
        $isXml = str_starts_with(ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head)), '<');
        [$mime, $ext] = match (true) {
            $d['kind'] === 'pdf' && str_starts_with($head, '%PDF') => ['application/pdf', 'pdf'],
            $d['kind'] !== 'pdf' && $isXml => ['application/xml', 'xml'],
            $d['kind'] === 'cdr' && str_starts_with($head, "PK\x03\x04") => ['application/zip', 'zip'],
            default => $this->fail('file', ['pdf' => 'Sube el PDF del comprobante.', 'xml' => 'Sube el XML del comprobante.', 'cdr' => 'Sube la constancia (CDR) en XML o ZIP.'][$d['kind']]),
        };
        $fid = Invoicing::store($file, $mime, $ext, $doc->id);
        DB::update("update sales_documents set {$d['kind']}_file_id = ?, updated_at = now(), updated_by = ? where id = ?", [$fid, (string) auth()->id(), $doc->id]);

        return response()->json(['data' => $this->doc(Invoicing::find($doc->id))], 201);
    }

    public function retry(string $id): JsonResponse
    {
        $this->can('vta.sales_documents.generate');
        $doc = DB::selectOne('select * from sales_documents where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El comprobante no existe.');
        if ($doc->status !== 'pending') {
            throw new ApiProblem(409, 'conflict', 'Ya enviado', 'Solo se reintenta un comprobante pendiente de envío.');
        }

        return response()->json(['data' => $this->doc(DB::transaction(fn () => Invoicing::send($doc)))]);
    }

    public function refresh(string $id): JsonResponse
    {
        $this->can('vta.sales_documents.read');
        $doc = DB::selectOne('select * from sales_documents where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El comprobante no existe.');

        return response()->json(['data' => $this->doc(DB::transaction(fn () => Invoicing::refresh($doc)))]);
    }

    public function download(string $id, string $kind): JsonResponse
    {
        $this->can('vta.sales_documents.read');
        $doc = DB::selectOne('select * from sales_documents where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El comprobante no existe.');
        $fid = DB::transaction(fn () => Invoicing::fetch($doc, $kind));
        if (! $fid) {
            throw ApiProblem::notFound('Este comprobante aún no tiene su '.strtoupper($kind).'.');
        }

        return response()->json(['data' => ['file_id' => $fid]]);
    }

    // ------------------------------------------------------------------ SCR-VTA-20 Reportes

    public function reconciliation(Request $request): Response
    {
        $this->can('vta.orders.export');
        [$from, $to] = $this->period($request);
        $rows = DB::select(
            "select o.order_number, o.paid_at, o.status, o.payment_gateway_id, o.manual_payment_method, o.manual_payment_reference, o.total, o.refunded_total,
                    coalesce(o.buyer_legal_name, o.buyer_name) as buyer,
                    (select string_agg(distinct t.provider_reference, ', ') from payment_transactions t where t.order_id = o.id and t.kind = 'charge' and t.status = 'succeeded') as charge_ref,
                    (select max(t.amount) from payment_transactions t where t.order_id = o.id and t.kind = 'charge' and t.status = 'succeeded' and t.source <> 'api_response') as charged,
                    (select coalesce(sum(t.amount), 0) from payment_transactions t where t.order_id = o.id and t.kind = 'refund' and t.status = 'succeeded') as gateway_refunded,
                    (select string_agg(case d.document_type when 'receipt' then 'Boleta ' when 'invoice' then 'Factura ' else 'NC ' end || d.series || '-' || d.number, ', ' order by d.created_at)
                       from sales_documents d where d.order_id = o.id and d.deleted_at is null) as documents,
                    (select d.status from sales_documents d where d.order_id = o.id and d.document_type in ('receipt', 'invoice') and d.status <> 'voided' and d.deleted_at is null limit 1) as doc_status,
                    (select d.total from sales_documents d where d.order_id = o.id and d.document_type in ('receipt', 'invoice') and d.status <> 'voided' and d.deleted_at is null limit 1) as doc_total
               from orders o
              where o.deleted_at is null and (o.paid_at is not null or exists (select 1 from payment_transactions t where t.order_id = o.id))
                and coalesce(o.paid_at, o.created_at)::date between ? and ?
              order by coalesce(o.paid_at, o.created_at)", [$from, $to]);
        $st = VtaSales::ORDER_STATUS;
        $out = [['Conciliación de ventas de cursos'], ["Del {$from} al {$to}. Pedidos con la pasarela y con los comprobantes. Montos en soles. Sin datos de tarjeta."], [],
            ['Pedido', 'Fecha de pago', 'Estado', 'Canal', 'Medio o referencia', 'Comprador', 'Total del pedido', 'Cobrado en la pasarela', 'Reembolsado', 'Reembolsado en la pasarela',
                'Comprobantes', 'Estado del comprobante', 'Total del comprobante', 'Observación']];
        foreach ($rows as $r) {
            $online = $r->payment_gateway_id !== null && $r->manual_payment_method === null;
            $paid = in_array($r->status, VtaSales::SOLD, true);
            $obs = [];
            if ($online && $paid && $r->charged === null) {
                $obs[] = 'Pagado sin cobro confirmado en la pasarela';
            }
            if ($online && $r->charged !== null && ! Soles::of($r->charged)->isEqualTo(Soles::of($r->total))) {
                $obs[] = 'El monto cobrado no coincide';
            }
            if (! $paid && $r->charged !== null) {
                $obs[] = 'Cobro confirmado en la pasarela sin pedido pagado';
            }
            if ($paid && ! $r->doc_status) {
                $obs[] = 'Pagado sin comprobante';
            } elseif ($r->doc_total !== null && ! Soles::of($r->doc_total)->isEqualTo(Soles::of($r->total))) {
                $obs[] = 'El total del comprobante no coincide';
            }
            if ($r->doc_status === 'rejected') {
                $obs[] = 'Comprobante rechazado';
            }
            $out[] = [$r->order_number, $r->paid_at ? substr((string) $r->paid_at, 0, 10) : '', $st[$r->status] ?? $r->status, $online ? 'En línea' : 'Manual',
                $online ? (string) $r->charge_ref : trim($r->manual_payment_method.' '.$r->manual_payment_reference), $r->buyer, (float) $r->total,
                $r->charged !== null ? (float) $r->charged : '', (float) $r->refunded_total, (float) $r->gateway_refunded, (string) $r->documents,
                $r->doc_status ? (Invoicing::STATUS[$r->doc_status] ?? $r->doc_status) : '', $r->doc_total !== null ? (float) $r->doc_total : '', $obs ? implode('; ', $obs) : 'Conforme'];
        }

        return $this->xlsx('Conciliación', $out, "conciliacion-ventas-{$from}-{$to}.xlsx");
    }

    public function refunds(Request $request): Response
    {
        $this->can('vta.orders.export');
        [$from, $to] = $this->period($request);
        $refunds = DB::select(
            "select a.occurred_at, o.order_number, coalesce(o.buyer_legal_name, o.buyer_name) as buyer, (a.changes->>'refund')::numeric as amount, a.changes->>'full' as full,
                    a.changes->>'reason' as reason, a.changes->>'gateway' as gateway, o.total
               from audit_logs a join orders o on o.id = a.entity_id
              where a.module_code = 'VTA' and a.entity_type = 'orders' and jsonb_exists(a.changes, 'refund') and (a.occurred_at at time zone 'America/Lima')::date between ? and ?
              order by a.occurred_at", [$from, $to]);
        $notes = DB::select(
            "select d.issue_date, d.series, d.number, o.order_number, r.series as rel_series, r.number as rel_number, d.customer_name, d.total, d.status
               from sales_documents d join orders o on o.id = d.order_id left join sales_documents r on r.id = d.related_document_id
              where d.document_type = 'credit_note' and d.deleted_at is null and d.issue_date between ? and ? order by d.issue_date, d.series, d.number", [$from, $to]);
        $out = [['Reembolsos y notas de crédito'], ["Del {$from} al {$to}. Montos en soles."], [],
            ['Fecha', 'Pedido', 'Comprador', 'Total del pedido', 'Reembolsado', 'Tipo', 'Dónde', 'Motivo']];
        $sum = Soles::zero();
        foreach ($refunds as $r) {
            $sum = $sum->plus(Soles::of($r->amount));
            $out[] = [substr((string) $r->occurred_at, 0, 10), $r->order_number, $r->buyer, (float) $r->total, (float) $r->amount, $r->full === 'true' ? 'Total' : 'Parcial',
                $r->gateway === 'refunded' ? 'En la pasarela' : 'Manual', (string) $r->reason];
        }
        $out[] = ['', '', 'Total reembolsado', '', Soles::num($sum)];
        $out[] = [];
        $out[] = ['Notas de crédito'];
        $out[] = ['Fecha', 'Nota de crédito', 'Pedido', 'Comprobante que modifica', 'Cliente', 'Total', 'Estado'];
        foreach ($notes as $n) {
            $out[] = [(string) $n->issue_date, "{$n->series}-{$n->number}", $n->order_number, $n->rel_series ? "{$n->rel_series}-{$n->rel_number}" : '', $n->customer_name, (float) $n->total,
                Invoicing::STATUS[$n->status] ?? $n->status];
        }

        return $this->xlsx('Reembolsos', $out, "reembolsos-notas-credito-{$from}-{$to}.xlsx");
    }

    // ------------------------------------------------------------------ Apoyo

    private function newManual(array $d, string $series): object
    {
        $o = DB::selectOne('select * from orders where id = ? and deleted_at is null', [$d['order_id']]) ?? throw ApiProblem::notFound('El pedido no existe.');
        if (! in_array($o->status, VtaSales::SOLD, true)) {
            $this->fail('order_id', 'Solo se registra el comprobante de un pedido pagado.');
        }
        $type = $d['document_type'];
        $me = (string) auth()->id();
        if ($type === 'credit_note') {
            $rel = ! empty($d['related_document_id']) ? DB::selectOne("select * from sales_documents where id = ? and order_id = ? and document_type in ('receipt', 'invoice') and deleted_at is null",
                [$d['related_document_id'], $o->id]) : null;
            if (! $rel) {
                $this->fail('related_document_id', 'Elige el comprobante que modifica la nota de crédito.');
            }
            if (empty($d['total']) || Soles::of((string) $d['total'])->isGreaterThan(Soles::of($rel->total))) {
                $this->fail('total', 'Escribe el total de la nota de crédito (no mayor que el del comprobante).');
            }
            $total = Soles::of((string) $d['total']);
            $taxable = Soles::proportion($total, Soles::of($rel->taxable_amount), Soles::of($rel->total));

            return DB::selectOne(
                "insert into sales_documents (company_id, order_id, document_type, series, number, issue_date, related_document_id, customer_document_type, customer_document_number,
                    customer_name, customer_address, taxable_amount, igv_amount, total, provider, status, created_by, updated_by)
                 values (?, ?, 'credit_note', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'manual', 'pending', ?, ?) returning *",
                [$o->company_id, $o->id, $series, $d['number'], $d['issue_date'], $rel->id, $rel->customer_document_type, $rel->customer_document_number, $rel->customer_name, $rel->customer_address,
                    Soles::str($taxable), Soles::str($total->minus($taxable)), Soles::str($total), $me, $me]);
        }
        if ($type === 'invoice' && ! $o->buyer_ruc) {
            $this->fail('document_type', 'Para una factura el comprador debe tener RUC.');
        }
        if (DB::selectOne("select 1 as ok from sales_documents where order_id = ? and document_type in ('receipt', 'invoice') and status not in ('voided', 'rejected') and deleted_at is null", [$o->id])) {
            $this->fail('order_id', 'El pedido ya tiene su comprobante: complétalo en lugar de crear otro.');
        }
        [$ct, $cn, $name] = $type === 'invoice' ? ['RUC', (string) $o->buyer_ruc, (string) $o->buyer_legal_name]
            : [in_array($o->buyer_document_type, ['DNI', 'CE', 'RUC', 'PASSPORT'], true) ? $o->buyer_document_type : 'OTHER', (string) $o->buyer_document_number, (string) $o->buyer_name];

        return DB::selectOne(
            "insert into sales_documents (company_id, order_id, document_type, series, number, issue_date, customer_document_type, customer_document_number, customer_name, customer_address,
                taxable_amount, igv_amount, total, provider, status, created_by, updated_by)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'manual', 'pending', ?, ?) returning *",
            [$o->company_id, $o->id, $type, $series, $d['number'], $d['issue_date'], $ct, FieldCipher::encrypt(strtoupper($cn)), $name, $type === 'invoice' ? $o->buyer_fiscal_address : null,
                $o->subtotal, $o->igv_total, $o->total, $me, $me]);
    }

    private function doc(object $d): array
    {
        return ['id' => $d->id, 'document_type' => $d->document_type, 'type_label' => Invoicing::TYPES[$d->document_type] ?? $d->document_type, 'series' => $d->series, 'number' => (int) $d->number,
            'issue_date' => $d->issue_date, 'total' => (float) $d->total, 'provider' => $d->provider,
            'status_label' => Invoicing::STATUS[$d->status] ?? $d->status, 'status' => $d->status, 'sunat_description' => $d->sunat_description,
            'retry_count' => (int) $d->retry_count, 'next_retry_at' => $d->next_retry_at,
            'last_error' => $d->last_error, 'related_document_id' => $d->related_document_id, 'has_pdf' => (bool) $d->pdf_file_id, 'has_xml' => (bool) $d->xml_file_id, 'has_cdr' => (bool) $d->cdr_file_id];
    }

    private function audit(string $entity, string $id, array $changes): void
    {
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', 'update', 'VTA', ?, ?, ?::jsonb)",
            [app(CompanyContext::class)->companyId, (string) auth()->id(), app(CompanyContext::class)->roleCode, $entity, $id, json_encode($changes)]);
    }

    private function xlsx(string $sheet, array $rows, string $name): Response
    {
        return response(Xlsx::build($sheet, $rows, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    private function period(Request $request): array
    {
        $d = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return [$d['from'] ?? now('America/Lima')->startOfMonth()->toDateString(), $d['to'] ?? now('America/Lima')->toDateString()];
    }

    private function arr(mixed $v): array
    {
        return is_array($v) ? $v : array_values(array_filter(explode(',', trim((string) $v, '{}'))));
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede hacer esto en la venta de cursos.');
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
