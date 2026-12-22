<?php

namespace App\Modules\AUL;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\NOT\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Venta de cursos (M-VTA):
 *  GET  /vta/seats.xlsx                    §11: cupos vendidos, asignados y completados por empresa compradora
 *  GET  /vta/learners/{id}/export.xlsx     SCR-VTA-09: datos de un participante externo para atender su solicitud ARCO
 *  GET  /vta/portal/arco                   RN-VTA-19: solicitudes ARCO del participante (su portal)
 *  POST /vta/portal/arco                   RN-VTA-19: el participante ejerce un derecho ARCO desde su portal
 *  GET  /vta/portal/my-data.xlsx           RN-VTA-19 (acceso): el participante descarga sus propios datos
 */
class VtaReportsController extends Controller
{
    private const ARCO_TYPES = ['access' => 'Acceso', 'rectification' => 'Rectificación', 'cancellation' => 'Cancelación', 'opposition' => 'Oposición', 'portability' => 'Portabilidad'];

    public function seats(): Response
    {
        $this->can('vta.orders.export');
        $rows = DB::select(
            "select coalesce(nullif(l.buyer_legal_name, ''), 'Sin razón social') as buyer, l.buyer_ruc, c.title as course, l.license_code, l.seats_purchased, l.expires_at, l.status,
                    (select count(*) from license_assignments a where a.course_license_id = l.id and a.deleted_at is null and a.status <> 'released') as assigned,
                    (select count(*) from license_assignments a join course_enrollments e on e.id = a.enrollment_id
                      where a.course_license_id = l.id and a.deleted_at is null and a.status <> 'released' and e.status = 'completed') as completed
               from course_licenses l join courses c on c.id = l.course_id
              where l.deleted_at is null order by buyer, l.buyer_ruc, c.title");
        $out = [['CUPOS POR EMPRESA COMPRADORA'], ['Generado: '.now('America/Lima')->format('d/m/Y H:i')], [],
            ['Empresa compradora', 'RUC', 'Curso', 'Código de cupos', 'Vendidos', 'Asignados', 'Completados', 'Disponibles', '% completado', 'Vence', 'Estado']];
        $tot = [];
        foreach ($rows as $r) {
            $sold = (int) $r->seats_purchased;
            $out[] = [$r->buyer, (string) $r->buyer_ruc, $r->course, $r->license_code, $sold, (int) $r->assigned, (int) $r->completed, max(0, $sold - (int) $r->assigned),
                $sold ? (int) round(100 * $r->completed / $sold) : null, $r->expires_at ? date('d/m/Y', strtotime($r->expires_at)) : '', $r->status];
            $k = $r->buyer.'|'.$r->buyer_ruc;
            $tot[$k] ??= [$r->buyer, (string) $r->buyer_ruc, 0, 0, 0];
            $tot[$k][2] += $sold;
            $tot[$k][3] += (int) $r->assigned;
            $tot[$k][4] += (int) $r->completed;
        }
        $out[] = [];
        $out[] = ['Totales por empresa compradora', '', 'Vendidos', 'Asignados', 'Completados'];
        foreach ($tot as $t) {
            $out[] = [$t[0], $t[1], $t[2], $t[3], $t[4]];
        }

        return $this->xlsx('cupos-por-empresa', 'Cupos', $out);
    }

    public function learnerExport(string $id): Response
    {
        $this->can('vta.external_learners.read');
        $l = DB::selectOne('select * from external_learners where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El participante no existe.');

        return $this->xlsx('datos-participante', 'Datos', $this->learnerData($l, true));
    }

    public function myData(): Response
    {
        $l = $this->me();

        return $this->xlsx('mis-datos', 'Mis datos', $this->learnerData($l, false));
    }

    public function arcoIndex(): JsonResponse
    {
        $l = $this->me();

        return response()->json(['data' => DB::select('select id, request_type, received_at, due_on, status, resolution, resolved_at from arco_requests
                                                         where external_learner_id = ? and deleted_at is null order by received_at desc', [$l->id])]);
    }

    public function arcoStore(Request $request): JsonResponse
    {
        $l = $this->me();
        $d = $request->validate([
            'request_type' => ['required', 'in:'.implode(',', array_keys(self::ARCO_TYPES))],
            'description' => ['required', 'string', 'min:5', 'max:2000'],
        ], ['request_type.required' => 'Elige qué derecho quieres ejercer.', 'description.required' => 'Cuéntanos qué necesitas.', 'description.min' => 'Cuéntanos un poco más.']);
        // Mismo plazo que las solicitudes de los trabajadores (PrivacyRules, D.S. 016-2024-JUS; parámetros a confirmar).
        $key = $d['request_type'] === 'access' ? 'arco_access_response_business_days' : 'arco_response_business_days';
        $today = now('America/Lima')->toDateString();
        $due = DB::selectOne('select add_business_days(?::date, ?) as d', [$today, max(0, (int) LegalParams::number($key, $d['request_type'] === 'access' ? 20 : 10, $today))])->d;
        $company = app(CompanyContext::class)->companyId;
        $id = DB::selectOne("insert into arco_requests (company_id, external_learner_id, requester_name, requester_contact, request_type, channel, received_at, description,
                                legal_parameter_key, due_on, status, created_by, updated_by)
                             values (?, ?, ?, ?, ?, 'app', now(), ?, ?, ?, 'received', ?, ?) returning id",
            [$company, $l->id, trim($l->first_name.' '.$l->last_name), $l->email, $d['request_type'], trim($d['description']), $key, $due, (string) auth()->id(), (string) auth()->id()])->id;
        // Aviso a los administradores de la cuenta, como una solicitud de un trabajador (trb.arco_received).
        Notify::users(Notify::roles(['account_admin']), 'trb.arco_received', 'TRB', $id, 'Nueva solicitud ARCO',
            'Solicitud de '.mb_strtolower(self::ARCO_TYPES[$d['request_type']]).' de un participante externo: respóndela antes del '.date('d/m/Y', strtotime($due)).'.',
            '/m/trb?t=arco_requests&open='.$id, 'high', 'trb.arco_received:'.$id);

        return response()->json(['data' => ['id' => $id, 'due_on' => $due]], 201);
    }

    /** Datos del participante: perfil, consentimientos, pedidos, matrículas y certificados (sin datos de tarjeta). */
    private function learnerData(object $l, bool $forStaff): array
    {
        $out = [['DATOS PERSONALES DEL PARTICIPANTE'], ['Generado: '.now('America/Lima')->format('d/m/Y H:i').($forStaff ? ' · para atender una solicitud ARCO' : '')], [],
            ['Dato', 'Valor'],
            ['Nombres', $l->first_name], ['Apellidos', $l->last_name], ['Documento', $l->document_type.' ***'.$l->document_last4], ['Correo', $l->email],
            ['Celular', (string) $l->phone_e164], ['Empresa compradora', trim(($l->buyer_company_name ?? '').' '.($l->buyer_company_ruc ? '(RUC '.$l->buyer_company_ruc.')' : ''))],
            ['Aceptó el aviso de privacidad', $l->data_consent_at ? date('d/m/Y H:i', strtotime($l->data_consent_at)).' (versión '.$l->consent_text_version.')' : 'No consta'],
            ['Publicidad por correo', $l->marketing_consent ? 'Sí, desde '.date('d/m/Y', strtotime((string) $l->marketing_consent_at)) : 'No'],
            ['Origen del registro', (string) $l->source], ['Estado', (string) $l->status], [],
            ['PEDIDOS'], ['Número', 'Fecha', 'Estado', 'Total', 'Reembolsado']];
        foreach (DB::select('select order_number, created_at, status, total, refunded_total from orders where external_learner_id = ? and deleted_at is null order by created_at', [$l->id]) as $o) {
            $out[] = [$o->order_number, date('d/m/Y', strtotime($o->created_at)), $o->status, (float) $o->total, (float) $o->refunded_total];
        }
        $out[] = [];
        $out[] = ['MATRÍCULAS'];
        $out[] = ['Curso', 'Matriculado', 'Estado', 'Avance (%)'];
        foreach (DB::select('select c.title, e.enrolled_at, e.status, e.progress_pct from course_enrollments e join courses c on c.id = e.course_id
                              where e.external_learner_id = ? and e.deleted_at is null order by e.enrolled_at', [$l->id]) as $e) {
            $out[] = [$e->title, $e->enrolled_at ? date('d/m/Y', strtotime($e->enrolled_at)) : '', $e->status, $e->progress_pct === null ? null : (float) $e->progress_pct];
        }
        $out[] = [];
        $out[] = ['CERTIFICADOS'];
        $out[] = ['Curso', 'Código', 'Emitido', 'Vence', 'Estado'];
        foreach (DB::select('select course_title, certificate_code, issued_on, expires_on, status from training_certificates where external_learner_id = ? and deleted_at is null order by issued_on', [$l->id]) as $c) {
            $out[] = [$c->course_title, $c->certificate_code, $c->issued_on ? date('d/m/Y', strtotime($c->issued_on)) : '', $c->expires_on ? date('d/m/Y', strtotime($c->expires_on)) : 'Sin vencimiento', $c->status];
        }

        return $out;
    }

    private function me(): object
    {
        return DB::selectOne('select * from external_learners where user_id = ? and deleted_at is null', [(string) auth()->id()])
            ?? throw ApiProblem::notFound('Tu cuenta no tiene datos de participante.');
    }

    private function xlsx(string $file, string $sheet, array $rows): Response
    {
        return response(Xlsx::build($sheet, $rows, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$file.'.xlsx"',
        ]);
    }

    private function can(string $p): void
    {
        // El participante externo, el trabajador y el contratista tienen permisos de lectura solo para lo suyo (el motor
        // REC los recorta); estas pantallas son de gestión de ventas y muestran a todos los compradores.
        $outsider = in_array(app(CompanyContext::class)->roleCode, ['external_learner', 'worker', 'contractor_admin'], true);
        if ($outsider || ! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no gestiona ventas.');
        }
    }
}
