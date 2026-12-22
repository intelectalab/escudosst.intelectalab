<?php

namespace App\Modules\AUL;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\Soles;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Venta de cursos (VTA), registrada por la empresa vendedora:
 *  POST /vta/sell                 pedido de una oferta para una persona (1 matrícula) o una empresa (cupos)
 *  POST /vta/orders/{id}/pay      registrar el pago manual {method: yape|plin|transfer|deposit|cash, reference, paid_on}
 *                                 (con la pasarela configurada en Proveedores y claves, el pago en línea se confirma solo)
 * Al pagarse: persona → participante externo matriculado en el curso; empresa → licencia con sus cupos para asignar.
 * El precio incluye IGV (18 %, parámetro igv_rate).
 */
class VtaController extends Controller
{
    public function sell(Request $request): JsonResponse
    {
        $this->can('vta.orders.create');
        $d = $request->validate([
            'course_offer_id' => ['required', 'uuid'],
            'buyer_type' => ['required', 'in:person,company'],
            'document_type' => ['required', 'in:DNI,CE,PTP,PASSPORT,RUC,OTHER'],
            'document_number' => ['required', 'string', 'min:6', 'max:20'],
            'first_name' => ['required_if:buyer_type,person', 'nullable', 'string', 'max:80'],
            'last_name' => ['required_if:buyer_type,person', 'nullable', 'string', 'max:80'],
            'legal_name' => ['required_if:buyer_type,company', 'nullable', 'string', 'max:160'],
            'ruc' => ['required_if:buyer_type,company', 'nullable', 'regex:/^(10|15|17|20)\d{9}$/'],
            'email' => ['required', 'email:rfc', 'max:160'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:500'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
        ], ['ruc.regex' => 'El RUC debe tener 11 dígitos y empezar con 10, 15, 17 o 20.', '*.required_if' => 'Completa este dato.']);
        $o = DB::selectOne("select * from course_offers where id = ? and deleted_at is null and status = 'published'", [$d['course_offer_id']]);
        if (! $o) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'La oferta no existe o no está publicada.', ['errors' => ['course_offer_id' => ['La oferta no existe o no está publicada.']]]);
        }
        $company = $d['buyer_type'] === 'company';
        $qty = $company ? (int) ($d['seats'] ?? 1) : 1;
        if ($company && ! $o->allows_company_purchase) {
            $this->fail('buyer_type', 'Esta oferta no se vende a empresas.');
        }
        if ($company && $o->min_company_seats && $qty < (int) $o->min_company_seats) {
            $this->fail('seats', "La compra para empresas es desde {$o->min_company_seats} cupos.");
        }
        // RN-VTA-12: el aforo cuenta lo vendido y lo reservado por pedidos pendientes que aún no vencen (también los del catálogo).
        $reserved = (int) DB::selectOne("select coalesce(sum(i.quantity), 0) as n from order_items i join orders p on p.id = i.order_id
                                          where i.course_offer_id = ? and i.deleted_at is null and p.status = 'pending_payment' and p.deleted_at is null
                                            and (p.expires_at is null or p.expires_at > now())", [$o->id])->n;
        if ($o->seats_total && (int) $o->seats_sold + $reserved + $qty > (int) $o->seats_total) {
            $left = max(0, (int) $o->seats_total - (int) $o->seats_sold - $reserved);
            $this->fail('seats', $left > 0 ? "Solo quedan {$left} cupos (contando los reservados por pedidos pendientes de pago)." : 'No quedan cupos: los que faltan están vendidos o reservados por pedidos pendientes de pago.');
        }
        $unit = Soles::of($o->sale_price ?? $o->list_price);
        $gross = $unit->multipliedBy($qty);
        $cp = VtaSales::coupon($d['coupon_code'] ?? null, $o, $gross, $d['email'], $d['document_number']);
        ['total' => $total, 'subtotal' => $sub, 'igv' => $igv] = VtaSales::amounts($o, $gross->minus($cp['discount']));
        $n = (int) DB::selectOne('select count(*) + 1 as n from orders')->n;
        do {
            $number = sprintf('PED-%s-%05d', date('Y'), $n++);
        } while (DB::selectOne('select 1 as ok from orders where order_number = ? and deleted_at is null', [$number]));
        $name = $company ? $d['legal_name'] : trim($d['first_name'].' '.$d['last_name']);
        $ctx = app(CompanyContext::class)->companyId;

        $id = DB::transaction(function () use ($ctx, $number, $d, $company, $name, $sub, $igv, $total, $o, $qty, $unit, $cp) {
            $learner = $company ? null : VtaSales::learner($ctx, $d, (string) auth()->id());
            VtaSales::assertNoActiveEnrollment($learner, $o->course_id);
            $id = DB::selectOne(
                "insert into orders (company_id, order_number, external_learner_id, buyer_type, buyer_document_type, buyer_document_number, buyer_name, buyer_email, buyer_ruc, buyer_legal_name,
                    billing_document_type, coupon_id, discount_total, subtotal, igv_rate, igv_total, total, idempotency_key, source, status, expires_at, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.18, ?, ?, ?, 'admin', 'pending_payment', now() + make_interval(mins => ?), ?, ?) returning id",
                [$ctx, $number, $learner, $d['buyer_type'], $d['document_type'], $d['document_number'], $name, $d['email'], $company ? $d['ruc'] : null, $company ? $d['legal_name'] : null,
                    $company ? 'invoice' : 'receipt', $cp['coupon_id'], Soles::str($cp['discount']), Soles::str($sub), Soles::str($igv), Soles::str($total), (string) Str::uuid(), VtaSales::ttlMinutes(), (string) auth()->id(), (string) auth()->id()]
            )->id;
            DB::insert(
                'insert into order_items (company_id, order_id, course_offer_id, course_id, description, item_type, quantity, unit_price, discount_amount, subtotal, igv_amount, total, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$ctx, $id, $o->id, $o->course_id, mb_substr($o->title, 0, 300), $company ? 'license' : 'individual', $qty, Soles::str($unit), Soles::str($cp['discount']), Soles::str($sub), Soles::str($igv), Soles::str($total), (string) auth()->id(), (string) auth()->id()]
            );

            return $id;
        });

        return response()->json(['data' => ['id' => $id, 'order_number' => $number, 'total' => Soles::num($total), 'igv' => Soles::num($igv), 'discount' => Soles::num($cp['discount'])]], 201);
    }

    public function pay(Request $request, string $id): JsonResponse
    {
        $this->can('vta.orders.update');
        $order = Str::isUuid($id) ? DB::selectOne('select * from orders where id = ? and deleted_at is null', [$id]) : null;
        if (! $order) {
            throw ApiProblem::notFound('El pedido no existe o es de otra empresa.');
        }
        if ($order->status === 'expired' || ($order->status === 'pending_payment' && $order->expires_at && strtotime($order->expires_at) <= time())) {
            throw new ApiProblem(409, 'conflict', 'Pedido vencido', 'El pedido venció sin pago y liberó sus cupos: crea un pedido nuevo.');
        }
        if ($order->status !== 'pending_payment') {
            throw new ApiProblem(409, 'conflict', 'Pedido cerrado', 'El pedido ya no está pendiente de pago.');
        }
        // RN-VTA-14: la matrícula manual exige medio, referencia y evidencia del pago.
        $p = $request->validate([
            'method' => ['required', 'in:yape,plin,transfer,deposit,cash'],
            'reference' => ['required_unless:method,cash', 'nullable', 'string', 'min:3', 'max:60'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
            'evidence_file_id' => ['required', 'uuid'],
        ], ['method.required' => 'Elige cómo pagó.', 'reference.required_unless' => 'Escribe el número de operación del pago.',
            'evidence_file_id.required' => 'Adjunta la constancia del pago (foto o captura).']);
        if (! DB::selectOne('select 1 as ok from files where id = ? and deleted_at is null', [$p['evidence_file_id']])) {
            $this->fail('evidence_file_id', 'La constancia adjunta no existe: súbela de nuevo.');
        }
        $labels = ['yape' => 'Yape', 'plin' => 'Plin', 'transfer' => 'Transferencia', 'deposit' => 'Depósito', 'cash' => 'Efectivo'];
        $note = 'Pago manual: '.$labels[$p['method']].(! empty($p['reference']) ? ' · operación '.$p['reference'] : '').' · '.date('d/m/Y', strtotime($p['paid_on'] ?? 'today'))
            .' · registrado por '.(DB::selectOne('select full_name from users where id = ?', [(string) auth()->id()])?->full_name ?? '');
        if (! empty($p['reference']) && DB::selectOne("select 1 as ok from orders where status in ('paid', 'fulfilled', 'partially_refunded', 'refunded') and notes ilike ? and deleted_at is null", ['%operación '.$p['reference'].'%'])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Ese número de operación ya se registró en otro pedido.', ['errors' => ['reference' => ['Ese número de operación ya se registró en otro pedido.']]]);
        }
        // Una matrícula vigente por persona y curso (docs/04): se avisa antes de cobrar en lugar de fallar al insertar.
        foreach (DB::select("select course_id from order_items where order_id = ? and item_type <> 'license' and deleted_at is null", [$order->id]) as $it) {
            VtaSales::assertNoActiveEnrollment($order->external_learner_id, $it->course_id, 'El comprador');
        }
        $result = DB::transaction(function () use ($order, $note, $p) {
            // Revisión de seguridad (doble pago): el update solo pasa si el pedido sigue pendiente; el segundo de dos pagos
            // simultáneos no cambia ninguna fila, recibe 409 y no vuelve a entregar matrículas, cupos ni uso del cupón.
            if (DB::update("update orders set status = 'paid', paid_at = ?::date + (now()::time), notes = concat_ws(' ', notes, ?::text), manual_payment_method = ?, manual_payment_reference = ?,
                               manual_payment_evidence_file_id = ?, updated_by = ? where id = ? and status = 'pending_payment'",
                [$p['paid_on'] ?? date('Y-m-d'), $note, $p['method'], $p['reference'] ?? null, $p['evidence_file_id'], (string) auth()->id(), $order->id]) === 0) {
                throw new ApiProblem(409, 'conflict', 'Pedido cerrado', 'El pedido ya no está pendiente de pago.');
            }

            // RN-VTA-11 y 13: uso del cupón, matrícula o cupos.
            return VtaSales::deliver($order, (string) auth()->id());
        });
        // RN-VTA-14: la matrícula por pago manual queda en la bitácora con su canal (manual), medio, referencia y evidencia.
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', 'update', 'VTA', 'orders', ?, ?::jsonb)",
            [$order->company_id, (string) auth()->id(), app(CompanyContext::class)->roleCode, $order->id, json_encode(['status' => ['from' => 'pending_payment', 'to' => 'paid'],
                'channel' => 'manual', 'method' => $p['method'], 'reference' => $p['reference'] ?? null, 'paid_on' => $p['paid_on'] ?? date('Y-m-d'),
                'evidence_file_id' => $p['evidence_file_id'], 'total' => (float) $order->total])]);
        // M-AUL §10 y M-VTA §10 (avisos), SCR-VTA-18 (portal) y RN-VTA-17 (comprobante de la empresa vendedora): nunca interrumpen el pago.
        $doc = VtaSales::afterPaid($order);

        return response()->json(['data' => ['status' => DB::selectOne('select status from orders where id = ?', [$order->id])->status, 'manual' => true, 'delivered' => $result,
            'document' => $doc['document'] ? ['id' => $doc['document']->id, 'number' => $doc['document']->series.'-'.$doc['document']->number, 'status' => $doc['document']->status] : null,
            'document_note' => $doc['note']]]);
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no gestiona ventas.');
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
