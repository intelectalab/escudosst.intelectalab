<?php

namespace App\Modules\AUL;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Contracts\MailChannel;
use App\Core\Http\ApiProblem;
use App\Core\Support\CompanySettings;
use App\Core\Support\Soles;
use App\Core\Support\UploadGuard;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Invoicing\Invoicing;
use App\Modules\AUL\Payments\Gateways;
use App\Modules\REC\Rules\PeopleRules;
use App\Modules\TRB\SheetReader;
use App\Modules\WEB\Mail\SiteRequestMail;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gestión de la venta de cursos (M-VTA), para la empresa vendedora:
 *  POST /vta/orders/{id}/refund               SCR-VTA-07: reembolso total o parcial {amount, reason, seats?}; el total no supera lo cobrado (RN-VTA-18).
 *                                             Total: matrículas canceladas, certificados anulados por «reembolso», cupos anulados y aforo liberado.
 *  GET  /vta/licenses/{id}/assignments        SCR-VTA-08/19: cupos de una empresa compradora con el avance de cada asignado
 *  POST /vta/licenses/{id}/assignments        asigna un cupo {document_type, document_number, first_name, last_name, email} y matricula (RN-VTA-15)
 *  POST /vta/license-assignments/{id}/release libera un cupo solo si el asignado no inició el curso {reason}
 *  GET  /vta/dashboard?from=&to=              SCR-VTA-01: ventas, pedidos, ticket promedio, cupos, cursos más vendidos y cupones
 *  GET  /vta/reports.xlsx?from=&to=           SCR-VTA-20: ventas por pedido con curso, canal, cupón, comprador, pago y reembolso
 *  (Las campañas de recomendación, SCR-VTA-14, están en VtaCampaignController.)
 * El reembolso de un pedido cobrado en línea se ejecuta en la pasarela; al confirmarse se pide la nota de crédito (RN-VTA-17).
 */
class VtaSalesController extends Controller
{
    public function refund(Request $request, string $id): JsonResponse
    {
        $this->can('vta.orders.update');
        $o = $this->order($id);
        if (! in_array($o->status, ['paid', 'fulfilled', 'partially_refunded'], true)) {
            throw new ApiProblem(409, 'conflict', 'Sin cobro', 'Solo se reembolsa un pedido pagado.');
        }
        $left = Soles::of($o->total)->minus(Soles::of($o->refunded_total));
        $d = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
            'seats' => ['nullable', 'integer', 'min:1'],
        ], ['amount.required' => 'Escribe el importe a devolver.', 'reason.required' => 'Escribe el motivo del reembolso.']);
        $amount = Soles::of((string) $d['amount']);
        if ($amount->isGreaterThan($left)) {
            $this->fail('amount', 'El reembolso no puede superar lo cobrado: quedan '.Soles::format($left).' por devolver.');
        }
        $me = (string) auth()->id();
        // docs/05 §4.10: si la empresa lo configuró, el reembolso queda registrado y lo confirma otra persona.
        if (CompanySettings::value('refund_second_approval') === true) {
            if (DB::selectOne("select 1 as ok from refund_requests where order_id = ? and status = 'pending'", [$o->id])) {
                throw new ApiProblem(409, 'conflict', 'Reembolso por confirmar', 'Este pedido ya tiene un reembolso esperando la confirmación de otra persona.');
            }
            $rid = DB::selectOne('insert into refund_requests (company_id, order_id, amount, seats, reason, requested_by) values (?, ?, ?, ?, ?, ?) returning id',
                [$o->company_id, $o->id, Soles::str($amount), $d['seats'] ?? null, trim($d['reason']), $me])->id;
            $this->auditRefund($o, $me, ['refund_requested' => Soles::str($amount), 'reason' => trim($d['reason']), 'request_id' => $rid]);

            return response()->json(['data' => ['status' => 'pending_confirmation', 'request_id' => $rid, 'refunded' => 0]], 202);
        }

        return $this->executeRefund($o, $amount, trim($d['reason']), isset($d['seats']) ? (int) $d['seats'] : null);
    }

    /** Reembolso del pedido que espera confirmación (si hay). */
    public function refundRequest(string $id): JsonResponse
    {
        $this->can('vta.orders.read');
        $o = $this->order($id);
        $r = DB::selectOne("select r.id, r.amount, r.seats, r.reason, r.requested_at, r.requested_by, u.full_name as requested_by_name
                              from refund_requests r left join users u on u.id = r.requested_by where r.order_id = ? and r.status = 'pending'", [$o->id]);

        return response()->json(['data' => $r ? ['id' => $r->id, 'amount' => (float) $r->amount, 'seats' => $r->seats === null ? null : (int) $r->seats, 'reason' => $r->reason,
            'requested_at' => $r->requested_at, 'requested_by_name' => $r->requested_by_name, 'mine' => $r->requested_by === (string) auth()->id()] : null]);
    }

    /** docs/05 §4.10: otra persona (no quien lo registró) confirma el reembolso y recién ahí se ejecuta. */
    public function confirmRefund(string $id): JsonResponse
    {
        $this->can('vta.orders.update');
        $r = $this->pendingRefund($id);
        if ($r->requested_by === (string) auth()->id()) {
            throw ApiProblem::forbidden('El reembolso lo confirma una persona distinta de quien lo registró.');
        }
        $o = $this->order($r->order_id);
        if (! in_array($o->status, ['paid', 'fulfilled', 'partially_refunded'], true)) {
            throw new ApiProblem(409, 'conflict', 'Sin cobro', 'Solo se reembolsa un pedido pagado.');
        }
        // Revisión de seguridad: dos aprobadores a la vez no ejecutan el mismo reembolso. La solicitud se toma con un update
        // condicionado a 'pending'; si el reembolso no llega a hacerse, vuelve a quedar por confirmar.
        if (DB::update("update refund_requests set status = 'confirmed', decided_by = ?, decided_at = now(), updated_at = now() where id = ? and status = 'pending'",
            [(string) auth()->id(), $r->id]) === 0) {
            throw new ApiProblem(409, 'conflict', 'Reembolso ya decidido', 'Otra persona ya confirmó o rechazó este reembolso.');
        }
        try {
            return $this->executeRefund($o, Soles::of($r->amount), $r->reason, $r->seats === null ? null : (int) $r->seats);
        } catch (\Throwable $e) {
            DB::update("update refund_requests set status = 'pending', decided_by = null, decided_at = null, updated_at = now() where id = ? and status = 'confirmed'", [$r->id]);
            throw $e;
        }
    }

    public function rejectRefund(Request $request, string $id): JsonResponse
    {
        $this->can('vta.orders.update');
        $r = $this->pendingRefund($id);
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], ['reason.required' => 'Escribe por qué no se confirma el reembolso.']);
        $me = (string) auth()->id();
        if ($r->requested_by === $me) {
            throw ApiProblem::forbidden('El reembolso lo confirma o rechaza una persona distinta de quien lo registró.');
        }
        if (DB::update("update refund_requests set status = 'rejected', decided_by = ?, decided_at = now(), decision_note = ?, updated_at = now() where id = ? and status = 'pending'",
            [$me, trim($d['reason']), $r->id]) === 0) {
            throw new ApiProblem(409, 'conflict', 'Reembolso ya decidido', 'Otra persona ya confirmó o rechazó este reembolso.');
        }
        $this->auditRefund($this->order($r->order_id), $me, ['refund_rejected' => Soles::str(Soles::of($r->amount)), 'reason' => trim($d['reason']), 'request_id' => $r->id]);

        return response()->json(['data' => ['status' => 'rejected']]);
    }

    private function pendingRefund(string $id): object
    {
        $r = Str::isUuid($id) ? DB::selectOne("select * from refund_requests where id = ? and status = 'pending'", [$id]) : null;

        return $r ?? throw ApiProblem::notFound('No hay un reembolso por confirmar con ese número.');
    }

    /** @param array<string, mixed> $changes */
    private function auditRefund(object $o, string $me, array $changes): void
    {
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', 'update', 'VTA', 'orders', ?, ?::jsonb)",
            [$o->company_id, $me, app(CompanyContext::class)->roleCode, $o->id, json_encode($changes, JSON_UNESCAPED_UNICODE)]);
    }

    private function executeRefund(object $o, Money $amount, string $reason, ?int $seats): JsonResponse
    {
        $d = ['reason' => $reason, 'seats' => $seats];
        $me = (string) auth()->id();
        $why = "Reembolso del pedido {$o->order_number}: ".trim($d['reason']);

        // Revisión de seguridad (carrera e idempotencia del reembolso): el pedido se bloquea con «for update» y el saldo y los
        // cupos se revisan dentro de la transacción ANTES de llamar a la pasarela. Dos reembolsos a la vez se ordenan: el segundo
        // ve el refunded_total ya sumado. Si algo falla después de la pasarela, se deshace también el registro de la transacción
        // de reembolso, así que el reintento usa la misma clave de idempotencia y la pasarela no devuelve el dinero dos veces.
        [$o, $full, $gw, $out] = DB::transaction(function () use ($o, $amount, $me, $why, $d) {
            $o = DB::selectOne('select * from orders where id = ? and deleted_at is null for update', [$o->id]) ?? throw ApiProblem::notFound('El pedido no existe o es de otra empresa.');
            if (! in_array($o->status, ['paid', 'fulfilled', 'partially_refunded'], true)) {
                throw new ApiProblem(409, 'conflict', 'Sin cobro', 'Solo se reembolsa un pedido pagado.');
            }
            $left = Soles::of($o->total)->minus(Soles::of($o->refunded_total));
            if ($amount->isGreaterThan($left)) {
                $this->fail('amount', 'El reembolso no puede superar lo cobrado: quedan '.Soles::format($left).' por devolver.');
            }
            $full = $amount->isEqualTo($left);
            $items = DB::select('select * from order_items where order_id = ? and deleted_at is null', [$o->id]);
            $it = $lic = null;
            if (! $full && ! empty($d['seats'])) {
                // Parcial con cupos: solo cupos todavía no asignados de la licencia; se revisa antes de devolver el dinero.
                $it = collect($items)->firstWhere('course_license_id', '!=', null);
                $lic = $it ? DB::selectOne('select * from course_licenses where id = ? for update', [$it->course_license_id]) : null;
                if (! $lic || (int) $lic->seats_purchased - (int) $lic->seats_used < (int) $d['seats'] || (int) $lic->seats_purchased - (int) $d['seats'] < 1) {
                    $this->fail('seats', 'Solo se pueden descontar cupos que aún no se asignaron.');
                }
            }
            // RN-VTA-18: si el pedido se cobró en línea, el reembolso se ejecuta en la pasarela contra el cobro original; si no (o su
            // pasarela no está integrada), se registra el reembolso manual.
            $gw = Gateways::refund($o, $amount, trim($d['reason']));
            if ($gw && $gw->status === 'failed') {
                return [$o, $full, $gw, null];   // se guarda solo el intento rechazado; el pedido no cambia
            }

            $out = ['enrollments_cancelled' => 0, 'certificates_voided' => 0, 'seats_removed' => 0];
            if ($full) {
                foreach ($items as $it) {
                    $enr = array_column(DB::select(
                        'select e.id from course_enrollments e left join license_assignments a on a.id = e.license_assignment_id
                          where e.deleted_at is null and (e.order_item_id = ? or (a.course_license_id is not null and a.course_license_id = ?))', [$it->id, $it->course_license_id]), 'id');
                    if ($enr) {
                        $ids = '{'.implode(',', $enr).'}';
                        $out['certificates_voided'] += DB::update("update training_certificates set status = 'voided', voided_by = ?, voided_at = now(), void_reason = ?, updated_at = now()
                                                                    where course_enrollment_id = any(?::uuid[]) and status <> 'voided' and deleted_at is null", [$me, $why, $ids]);
                        $out['enrollments_cancelled'] += DB::update("update course_enrollments set status = 'cancelled', updated_at = now(), updated_by = ? where id = any(?::uuid[]) and status <> 'cancelled'", [$me, $ids]);
                        // RN-CAP-10: reevalúa en el momento los fotochecks de quienes perdieron el certificado.
                        $who = DB::select('select worker_id, contractor_worker_id from course_enrollments where id = any(?::uuid[])', [$ids]);
                        PeopleRules::refreshCredentialsFor(array_column($who, 'worker_id'), array_column($who, 'contractor_worker_id'));
                    }
                    if ($it->course_license_id) {
                        DB::update("update license_assignments set status = 'released', revoked_at = now(), revoke_reason = ?, updated_at = now() where course_license_id = ? and status <> 'released'", [$why, $it->course_license_id]);
                        DB::update("update course_licenses set status = 'refunded', updated_at = now() where id = ?", [$it->course_license_id]);
                    }
                    DB::update('update order_items set refunded_quantity = quantity, updated_at = now() where id = ?', [$it->id]);
                    DB::update('update course_offers set seats_sold = greatest(seats_sold - ?, 0), updated_at = now() where id = ?', [$it->quantity, $it->course_offer_id]);
                }
            } elseif (! empty($d['seats'])) {
                // Parcial con cupos: $it y $lic ya se revisaron (y bloquearon) antes de la pasarela.
                DB::update("update course_licenses set seats_purchased = seats_purchased - ?, status = case when seats_used >= seats_purchased - ? then 'exhausted' else status end, updated_at = now() where id = ?",
                    [$d['seats'], $d['seats'], $lic->id]);
                DB::update('update order_items set refunded_quantity = refunded_quantity + ?, updated_at = now() where id = ?', [$d['seats'], $it->id]);
                DB::update('update course_offers set seats_sold = greatest(seats_sold - ?, 0), updated_at = now() where id = ?', [$d['seats'], $it->course_offer_id]);
                $out['seats_removed'] = (int) $d['seats'];
            }
            DB::update("update orders set refunded_total = refunded_total + ?, status = ?, refunded_at = case when ? then now() else refunded_at end,
                               refund_reason = concat_ws(' | ', refund_reason, ?::text), updated_at = now(), updated_by = ? where id = ?",
                [Soles::str($amount), $full ? 'refunded' : 'partially_refunded', $full ? 'true' : 'false', Soles::format($amount).': '.trim($d['reason']), $me, $o->id]);

            return [$o, $full, $gw, $out];
        });
        if ($out === null) {
            throw new ApiProblem(409, 'conflict', 'Reembolso rechazado', 'La pasarela rechazó el reembolso'.($gw->message ? ": {$gw->message}" : '.').' No se cambió el pedido.');
        }
        $this->auditRefund($o, $me, ['refund' => Soles::str($amount), 'full' => $full, 'reason' => $d['reason'], 'gateway' => $gw ? 'refunded' : 'manual'] + $out);
        // RN-VTA-17: al confirmarse el reembolso se pide la nota de crédito ligada al comprobante original.
        try {
            $cn = DB::transaction(fn () => Invoicing::creditNote($o->id, $amount, trim($d['reason'])));
        } catch (\Throwable $e) {
            report($e);
            $cn = ['document' => null, 'note' => 'No se pudo pedir la nota de crédito: inténtalo desde Comprobantes.'];
        }
        // M-VTA §10: «Reembolso confirmado» → comprador, por correo, al confirmarse.
        // El reembolso ya quedó registrado: si el correo falla se informa en el registro, sin responder 500 (que invitaría a reintentar).
        if ($o->buyer_email) {
            try {
                $seller = DB::selectOne('select coalesce(trade_name, legal_name) as name from companies where id = ?', [$o->company_id])?->name ?? 'la empresa';
                app(MailChannel::class)->send($o->buyer_email, new SiteRequestMail(
                    explode(' ', trim((string) $o->buyer_name))[0] ?: 'Hola',
                    'Reembolso confirmado de tu pedido',
                    "{$seller} confirmó el reembolso de tu pedido. El abono se verá en tu medio de pago según los plazos de tu banco o billetera.",
                    [['Importe reembolsado', Soles::format($amount)], ['Tipo', $full ? 'Total' : 'Parcial'], ['Motivo', trim($d['reason'])]]));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['data' => $out + ['status' => $full ? 'refunded' : 'partially_refunded', 'refunded' => Soles::num($amount), 'gateway' => $gw ? 'refunded' : 'manual',
            'credit_note' => $cn['document'] ? ['id' => $cn['document']->id, 'number' => $cn['document']->series.'-'.$cn['document']->number, 'status' => $cn['document']->status] : null,
            'credit_note_note' => $cn['note']]]);
    }

    public function assignments(string $id): JsonResponse
    {
        $this->can('vta.license_assignments.read');
        $lic = $this->license($id);
        VtaSales::syncAssignments(DB::connection(), $lic->id);   // assigned → started → completed según la matrícula
        $rows = DB::select(
            'select a.id, a.status, a.assigned_at, a.revoked_at, a.revoke_reason, l.first_name, l.last_name, l.email, l.document_last4,
                    e.status as enrollment_status, e.progress_pct, e.final_score, e.passed, e.certificate_id
               from license_assignments a join external_learners l on l.id = a.external_learner_id
               left join course_enrollments e on e.id = a.enrollment_id
              where a.course_license_id = ? and a.deleted_at is null order by a.assigned_at desc', [$lic->id]);

        return response()->json(['data' => ['license' => ['id' => $lic->id, 'code' => $lic->license_code, 'buyer' => $lic->buyer_legal_name, 'seats' => (int) $lic->seats_purchased,
            'used' => (int) $lic->seats_used, 'expires_at' => $lic->expires_at, 'status' => $lic->status], 'assignments' => $rows]]);
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $this->can('vta.license_assignments.create');
        $lic = $this->license($id);
        $d = $request->validate(self::PERSON, ['*.required' => 'Completa este dato.', 'document_number.regex' => 'Escribe el documento sin espacios ni guiones.']);

        return response()->json(['data' => $this->assignOne($lic, $d)], 201);
    }

    private const PERSON = [
        'document_type' => ['required', 'in:DNI,CE,PTP,PASSPORT'],
        'document_number' => ['required', 'string', 'min:6', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
        'first_name' => ['required', 'string', 'max:80'],
        'last_name' => ['required', 'string', 'max:80'],
        'email' => ['required', 'email:rfc', 'max:160'],
    ];

    /** Plantilla para asignar cupos desde Excel (SCR-VTA-19). */
    public function assignTemplate(string $id): \Illuminate\Http\Response
    {
        $this->can('vta.license_assignments.create');
        $lic = $this->license($id);
        $rows = [['ASIGNACIÓN DE CUPOS · '.$lic->license_code], ['Tipo de documento: DNI, CE, PTP o PASSPORT. Una persona por fila.'], [],
            ['Tipo de documento', 'Número de documento', 'Nombres', 'Apellidos', 'Correo']];

        return response(Xlsx::build('Cupos', $rows, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="asignar-cupos.xlsx"',
        ]);
    }

    /**
     * SCR-VTA-19 «importar Excel»: revisa cada fila (datos válidos, persona repetida, cupos que quedan, RN-VTA-15) y con «apply»
     * asigna las válidas con las mismas reglas que la asignación de a uno (matrícula, cuenta y aviso).
     */
    public function assignImport(Request $request, string $id): JsonResponse
    {
        $this->can('vta.license_assignments.create');
        $lic = $this->license($id);
        $request->validate(['file' => ['required', 'file', 'max:5120']], ['file.required' => 'Elige el archivo de Excel.']);
        $file = $request->file('file');
        // docs/10 §6: extensión y tipo real del contenido (magic bytes), no solo el nombre del archivo.
        UploadGuard::spreadsheet($file, 'file', 'Sube el archivo en Excel (.xlsx) o CSV.');
        try {
            $sheet = SheetReader::read($file->getRealPath(), $file->getClientOriginalName());
        } catch (\Throwable) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'No pudimos leer el archivo.', ['errors' => ['file' => ['No pudimos leer el archivo.']]]);
        }
        $titles = ['document_type' => 'tipo de documento', 'document_number' => 'número de documento', 'first_name' => 'nombres', 'last_name' => 'apellidos', 'email' => 'correo'];
        $map = null;
        $header = 0;
        foreach ($sheet as $n => $cells) {
            $c = array_map(fn ($x) => mb_strtolower(trim((string) $x)), $cells);
            if (in_array('número de documento', $c, true)) {
                $map = [];
                foreach ($titles as $k => $t) {
                    if (($i = array_search($t, $c, true)) !== false) {
                        $map[$k] = $i;
                    }
                }
                $header = $n;
                break;
            }
        }
        if (! $map || count($map) < 5) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'No encontramos la fila de títulos (Tipo de documento, Número de documento, Nombres, Apellidos, Correo). Usa la plantilla.',
                ['errors' => ['file' => ['No encontramos la fila de títulos. Usa la plantilla.']]]);
        }
        $apply = $request->boolean('apply');
        $left = (int) $lic->seats_purchased - (int) $lic->seats_used;
        $seen = [];
        $out = [];
        $saved = 0;
        foreach ($sheet as $n => $cells) {
            if ($n <= $header) {
                continue;
            }
            $d = [];
            foreach ($map as $k => $i) {
                $d[$k] = trim((string) ($cells[$i] ?? ''));
            }
            if (implode('', $d) === '') {
                continue;
            }
            $d['document_type'] = strtoupper($d['document_type'] ?: 'DNI');
            $v = validator($d, self::PERSON, ['*.required' => 'Falta :attribute.', 'document_number.regex' => 'El documento no debe tener espacios ni guiones.'],
                ['document_type' => 'el tipo de documento', 'document_number' => 'el número de documento', 'first_name' => 'los nombres', 'last_name' => 'los apellidos', 'email' => 'el correo']);
            $err = $v->fails() ? array_values(array_map(fn ($m) => $m[0], $v->errors()->toArray())) : [];
            $key = $d['document_type'].':'.$d['document_number'];
            if (! $err && isset($seen[$key])) {
                $err[] = 'Esta persona ya está en otra fila del archivo.';
            }
            $seen[$key] = true;
            if (! $err && DB::selectOne("select 1 as ok from license_assignments a join external_learners l on l.id = a.external_learner_id
                                          where a.course_license_id = ? and a.status <> 'released' and a.deleted_at is null and l.document_number_hash = decode(?, 'hex')",
                [$lic->id, hash_hmac('sha256', strtoupper($d['document_number']), (string) config('app.key'))])) {
                $err[] = 'Esta persona ya tiene un cupo de esta compra.';
            }
            if (! $err && $left <= 0) {
                $err[] = "No quedan cupos (se compraron {$lic->seats_purchased}).";
            }
            $row = ['row' => $n + 1, 'name' => trim($d['first_name'].' '.$d['last_name']), 'document' => $d['document_type'].' ***'.substr($d['document_number'], -4), 'email' => $d['email'],
                'action' => $err ? 'error' : 'assign', 'errors' => $err];
            if (! $err) {
                $left--;
                if ($apply) {
                    try {
                        $this->assignOne($this->license($id), $d);
                        $saved++;
                        $row['action'] = 'assigned';
                    } catch (ApiProblem $e) {
                        $row['action'] = 'error';
                        $row['errors'][] = $e->getMessage() ?: 'No se pudo asignar.';
                        $left++;
                    }
                }
            }
            $out[] = $row;
        }

        return response()->json(['data' => ['applied' => $apply, 'saved' => $saved, 'seats_left' => max(0, $left), 'rows' => $out]]);
    }

    /** Asigna un cupo a una persona: participante, asignación, matrícula, contador de cupos, cuenta y aviso (RN-VTA-15). */
    private function assignOne(object $lic, array $d): array
    {
        if ($lic->status === 'refunded' || $lic->status === 'expired' || ($lic->expires_at && strtotime($lic->expires_at) <= time())) {
            throw new ApiProblem(409, 'conflict', 'Cupos no disponibles', 'Estos cupos ya no se pueden asignar (vencidos o reembolsados).');
        }
        if ((int) $lic->seats_used >= (int) $lic->seats_purchased) {
            throw new ApiProblem(409, 'conflict', 'Sin cupos', "Ya se asignaron los {$lic->seats_purchased} cupos comprados.");
        }
        // RN-VTA-16 (revisión de seguridad): el representante del comprador no puede «descubrir» a una persona ya registrada
        // probando números de documento. Si el documento ya existe, el correo escrito tiene que coincidir con el guardado;
        // si no, la asigna la empresa vendedora.
        if (! in_array('vta.orders.update', Permissions::effective(), true)) {
            $hash = hash_hmac('sha256', strtoupper(trim((string) $d['document_number'])), (string) config('app.key'));
            $known = DB::selectOne("select lower(email) as email from external_learners where document_number_hash = decode(?, 'hex') and deleted_at is null", [$hash]);
            if ($known && $known->email !== mb_strtolower(trim((string) $d['email']))) {
                throw new ApiProblem(409, 'conflict', 'Persona ya registrada', 'Ese documento ya está registrado con otro correo. Pide a la empresa vendedora que asigne el cupo.');
            }
        }
        $me = (string) auth()->id();
        $res = DB::transaction(function () use ($lic, $d, $me) {
            $learner = VtaSales::learner($lic->company_id, $d, $me, $lic->buyer_ruc, $lic->buyer_legal_name);
            if (DB::selectOne("select 1 as ok from license_assignments where course_license_id = ? and external_learner_id = ? and status <> 'released' and deleted_at is null", [$lic->id, $learner])) {
                throw new ApiProblem(409, 'conflict', 'Ya asignado', 'Esa persona ya tiene un cupo de esta compra.');
            }
            VtaSales::assertNoActiveEnrollment($learner, $lic->course_id);
            $a = DB::selectOne("insert into license_assignments (company_id, course_license_id, external_learner_id, assigned_by, assigned_at, status, created_by, updated_by)
                                values (?, ?, ?, ?, now(), 'assigned', ?, ?) returning id", [$lic->company_id, $lic->id, $learner, $me, $me, $me])->id;
            $e = DB::selectOne("insert into course_enrollments (company_id, course_id, external_learner_id, source, license_assignment_id, enrolled_by, access_until, status, created_by, updated_by)
                                values (?, ?, ?, 'license', ?, ?, case when ?::int is null then null else now() + make_interval(days => ?::int) end, 'enrolled', ?, ?) returning id",
                [$lic->company_id, $lic->course_id, $learner, $a, $me, $lic->access_days, $lic->access_days, $me, $me])->id;
            DB::update('update license_assignments set enrollment_id = ? where id = ?', [$e, $a]);
            DB::update("update course_licenses set seats_used = seats_used + 1, status = case when seats_used + 1 >= seats_purchased then 'exhausted' else status end, updated_at = now() where id = ?", [$lic->id]);

            return ['assignment_id' => $a, 'enrollment_id' => $e];
        });
        try {
            VtaSales::ensureAccount(DB::selectOne('select external_learner_id from license_assignments where id = ?', [$res['assignment_id']])->external_learner_id);
            AulAlerts::enrolled([$res['enrollment_id']]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $res;
    }

    public function release(Request $request, string $id): JsonResponse
    {
        $perms = Permissions::effective();
        if (! in_array('vta.license_assignments.revoke', $perms, true) && ! in_array('vta.license_assignments.update', $perms, true)) {
            throw ApiProblem::forbidden('Tu rol no libera cupos.');
        }
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'Escribe el motivo.']);
        $a = Str::isUuid($id) ? DB::selectOne('select a.*, e.status as enr_status, e.started_at, e.progress_pct from license_assignments a left join course_enrollments e on e.id = a.enrollment_id
                                                 where a.id = ? and a.deleted_at is null', [$id]) : null;
        if (! $a) {
            throw ApiProblem::notFound('El cupo asignado no existe.');
        }
        $this->license($a->course_license_id);   // el representante solo libera cupos de su compra
        if ($a->status === 'released') {
            throw new ApiProblem(409, 'conflict', 'Ya liberado', 'Este cupo ya se liberó.');
        }
        if (in_array($a->status, ['started', 'completed'], true) || $a->started_at || (float) $a->progress_pct > 0 || ($a->enr_status && $a->enr_status !== 'enrolled')) {
            throw new ApiProblem(409, 'conflict', 'Curso iniciado', 'No se puede liberar: la persona ya inició el curso.');
        }
        DB::transaction(function () use ($a, $d) {
            DB::update("update license_assignments set status = 'released', revoked_at = now(), revoke_reason = ?, updated_at = now(), updated_by = ? where id = ?", [$d['reason'], (string) auth()->id(), $a->id]);
            if ($a->enrollment_id) {
                DB::update("update course_enrollments set status = 'cancelled', updated_at = now() where id = ?", [$a->enrollment_id]);
            }
            DB::update("update course_licenses set seats_used = greatest(seats_used - 1, 0), status = case when status = 'exhausted' then 'active' else status end, updated_at = now() where id = ?", [$a->course_license_id]);
        });

        return response()->json(['data' => ['released' => true]]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $this->can('vta.orders.read');
        [$from, $to] = $this->period($request);
        $k = DB::selectOne(
            "select coalesce(sum(total - refunded_total) filter (where status in ('paid', 'fulfilled', 'partially_refunded', 'refunded')), 0) as sales,
                    count(*) filter (where status in ('paid', 'fulfilled', 'partially_refunded')) as paid,
                    count(*) filter (where status = 'pending_payment' and (expires_at is null or expires_at > now())) as pending,
                    count(*) filter (where status in ('refunded', 'partially_refunded')) as refunded,
                    count(*) filter (where status = 'expired') as expired,
                    coalesce(sum(refunded_total), 0) as refunded_amount,
                    count(*) filter (where status in ('paid', 'fulfilled', 'partially_refunded') and coupon_id is not null) as with_coupon
               from orders where deleted_at is null and created_at::date between ? and ?", [$from, $to]);
        $paid = (int) $k->paid;
        $seats = DB::selectOne("select coalesce(sum(l.seats_purchased), 0) as sold, coalesce(sum(l.seats_used), 0) as used from course_licenses l
                                  join order_items i on i.id = l.order_item_id join orders o on o.id = i.order_id
                                 where l.deleted_at is null and l.status <> 'refunded' and o.created_at::date between ? and ?", [$from, $to]);
        $top = DB::select("select i.description as title, sum(i.quantity - i.refunded_quantity) as units, sum(i.total) as amount from order_items i join orders o on o.id = i.order_id
                            where o.deleted_at is null and o.status in ('paid', 'fulfilled', 'partially_refunded') and o.created_at::date between ? and ?
                            group by i.description order by amount desc limit 5", [$from, $to]);
        $coupons = DB::select("select c.code, count(o.id) as uses, sum(o.discount_total) as discount from orders o join coupons c on c.id = o.coupon_id
                                where o.deleted_at is null and o.status in ('paid', 'fulfilled', 'partially_refunded') and o.created_at::date between ? and ? group by c.code order by uses desc limit 5", [$from, $to]);

        return response()->json(['data' => [
            'from' => $from, 'to' => $to, 'currency' => 'PEN',
            'sales' => Soles::num(Soles::of($k->sales)), 'paid' => $paid, 'pending' => (int) $k->pending, 'refunded' => (int) $k->refunded, 'expired' => (int) $k->expired,
            'refunded_amount' => Soles::num(Soles::of($k->refunded_amount)),
            'average_ticket' => $paid ? Soles::num(Soles::of($k->sales)->dividedBy($paid, RoundingMode::HALF_UP)) : 0,
            'seats_sold' => (int) $seats->sold, 'seats_assigned' => (int) $seats->used, 'top_courses' => $top, 'coupons' => $coupons,
        ]]);
    }

    public function report(Request $request): Response
    {
        $this->can('vta.orders.export');
        [$from, $to] = $this->period($request);
        $rows = DB::select(
            "select o.order_number, o.created_at, o.paid_at, o.status, o.source, o.manual_payment_method, o.buyer_type, coalesce(o.buyer_legal_name, o.buyer_name) as buyer,
                    o.buyer_ruc, c.code as coupon, o.subtotal, o.discount_total, o.igv_total, o.total, o.refunded_total,
                    string_agg(i.description || ' x' || i.quantity, '; ') as items
               from orders o left join coupons c on c.id = o.coupon_id left join order_items i on i.order_id = o.id and i.deleted_at is null
              where o.deleted_at is null and o.created_at::date between ? and ?
              group by o.id, c.code order by o.created_at", [$from, $to]);
        $st = VtaSales::ORDER_STATUS;

        $ch = ['public_catalog' => 'En línea (catálogo)', 'admin' => 'Registrado por la empresa', 'api' => 'API'];
        $pm = ['yape' => 'Yape', 'plin' => 'Plin', 'transfer' => 'Transferencia', 'deposit' => 'Depósito', 'cash' => 'Efectivo', 'other' => 'Otro'];
        $out = [['Reporte de ventas de cursos'], ["Del {$from} al {$to}. Montos en soles. Sin datos de tarjeta."], [],
            ['Pedido', 'Fecha', 'Pagado', 'Estado', 'Canal', 'Medio de pago', 'Comprador', 'Tipo', 'RUC', 'Cursos', 'Cupón', 'Subtotal', 'Descuento', 'IGV', 'Total', 'Reembolsado']];
        foreach ($rows as $r) {
            $out[] = [$r->order_number, substr((string) $r->created_at, 0, 10), $r->paid_at ? substr((string) $r->paid_at, 0, 10) : '', $st[$r->status] ?? $r->status, $ch[$r->source] ?? $r->source,
                $r->manual_payment_method ? ($pm[$r->manual_payment_method] ?? $r->manual_payment_method) : '', $r->buyer, $r->buyer_type === 'company' ? 'Empresa' : 'Persona', $r->buyer_ruc ?? '',
                $r->items ?? '', $r->coupon ?? '', (float) $r->subtotal, (float) $r->discount_total, (float) $r->igv_total, (float) $r->total, (float) $r->refunded_total];
        }

        return response(Xlsx::build('Ventas', $out, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="ventas-cursos-'.$from.'-'.$to.'.xlsx"',
        ]);
    }

    private function period(Request $request): array
    {
        $d = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return [$d['from'] ?? now('America/Lima')->startOfMonth()->toDateString(), $d['to'] ?? now('America/Lima')->toDateString()];
    }

    private function order(string $id): object
    {
        $o = Str::isUuid($id) ? DB::selectOne('select * from orders where id = ? and deleted_at is null', [$id]) : null;

        return $o ?? throw ApiProblem::notFound('El pedido no existe o es de otra empresa.');
    }

    /** La empresa vendedora ve todos los cupos; el representante de la empresa compradora, solo los suyos (RN-VTA-16). */
    private function license(string $id): object
    {
        $l = Str::isUuid($id) ? DB::selectOne('select * from course_licenses where id = ? and deleted_at is null', [$id]) : null;
        if ($l && ! in_array('vta.orders.update', Permissions::effective(), true) && $l->manager_user_id !== (string) auth()->id()) {
            $l = null;
        }

        return $l ?? throw ApiProblem::notFound('Los cupos no existen o son de otra empresa.');
    }

    private function can(string $p): void
    {
        // El participante externo, el trabajador y el contratista tienen permisos de lectura solo para lo suyo (el motor
        // REC los recorta); estas pantallas son de gestión de ventas y muestran a todos los compradores.
        // Los cupos (license_assignments) sí los gestiona el representante del comprador: license() lo limita a SUS licencias.
        $outsider = ! str_starts_with($p, 'vta.license_assignments.')
            && in_array(app(CompanyContext::class)->roleCode, ['external_learner', 'worker', 'contractor_admin'], true);
        if ($outsider || ! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no gestiona ventas.');
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
