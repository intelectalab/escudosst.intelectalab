<?php

namespace App\Modules\WEB\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Core\Support\Sectors;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\WEB\Services\AssignmentNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Panel del dueño · Sitio web › Solicitudes (demo, contacto y cotización que llegan del sitio).
 *  GET   /internal/site/requests        lista (las más nuevas primero) y conteo por estado
 *  PATCH /internal/site/requests/{id}   cambia estado y nota interna
 *  POST  /internal/site/requests/{id}/assign   WEB-21: responsable de la solicitud (solo el Dueño)
 *  POST  /internal/site/requests/{id}/convert  WEB-21 (SCR-WEB-26): la convierte en cuenta de prueba (Profesional, docs/03 §9) e invita
 *                                              al administrador; la solicitud y su lead quedan «convertidos» con la cuenta (solo el Dueño)
 * M-WEB §3: Soporte atiende solo las solicitudes que tiene asignadas.
 */
class DemoRequestsController extends Controller
{
    public function __construct(private readonly AccountsService $accounts) {}

    public function index(Request $request): JsonResponse
    {
        [$mine, $bind] = LeadsController::onlyAssigned($request, 'd');
        $rows = DB::connection('platform')->select(
            "select d.id, d.request_type, d.full_name, d.company_name, trim(d.ruc) as ruc, d.job_title, d.email, d.phone, d.headcount, d.economic_sector,
                    d.interest_plan_code, d.message, d.marketing_consent, d.source_page, d.status, d.contacted_at, d.demo_scheduled_at,
                    d.discard_reason, d.notes, d.created_at, d.assigned_to, u.full_name as assigned_name, d.converted_account_id, a.name as converted_account
               from demo_requests d left join users u on u.id = d.assigned_to left join accounts a on a.id = d.converted_account_id
              where d.deleted_at is null{$mine}
              order by (d.status = 'new') desc, d.created_at desc
              limit 300", $bind
        );

        return response()->json(['data' => $rows, 'team' => LeadsController::team()]);
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['user_id' => ['nullable', 'uuid']]);
        $db = DB::connection('platform');
        if (! empty($d['user_id']) && ! $db->selectOne("select 1 as ok from users where id = ? and is_platform_staff and status = 'active' and deleted_at is null", [$d['user_id']])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige a una persona del equipo de la plataforma.', ['errors' => ['user_id' => ['Elige a una persona del equipo de la plataforma.']]]);
        }
        $r = $db->selectOne('select email, full_name, company_name, request_type, assigned_to from demo_requests where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('La solicitud no existe.');
        $db->update('update demo_requests set assigned_to = ?, updated_by = ? where id = ?', [$d['user_id'] ?? null, $request->user()->id, $id]);
        // El lead de la misma persona queda con el mismo responsable si aún no tiene uno.
        $db->update('update marketing_leads set assigned_to = coalesce(assigned_to, ?) where email = lower(?) and deleted_at is null', [$d['user_id'] ?? null, $r->email]);
        $this->accounts->audit($request->user()->id, 'demo_request_assigned', 'demo_requests', $id, ['assigned_to' => $d['user_id'] ?? null]);
        if (($d['user_id'] ?? null) !== $r->assigned_to) {
            $kind = ['demo' => 'solicitud de demo', 'contact' => 'consulta', 'quote' => 'solicitud de cotización'][$r->request_type] ?? 'solicitud';
            AssignmentNotice::send($d['user_id'] ?? null, (string) $request->user()->id, "Te asignaron una {$kind}: {$r->company_name}",
                'Quedó a tu cargo. Contáctala desde el panel.', [['Empresa', (string) $r->company_name], ['Contacto', (string) $r->full_name], ['Correo', (string) $r->email]],
                '/plataforma/sitio/solicitudes');
        }

        return response()->json(['data' => ['id' => $id, 'assigned_to' => $d['user_id'] ?? null]]);
    }

    public function convert(Request $request, string $id): JsonResponse
    {
        // Una conversión a la vez por solicitud: un doble clic no crea dos cuentas de prueba ni dos invitaciones.
        // La solicitud se vuelve a leer ya con el candado puesto.
        $lock = Cache::lock('demo_request_convert:'.$id, 120);
        if (! $lock->get()) {
            throw new ApiProblem(409, 'conflict', 'En curso', 'Esta solicitud ya se está convirtiendo. Espera un momento y vuelve a cargar.');
        }
        try {
            return $this->convertLocked($request, $id);
        } finally {
            $lock->release();
        }
    }

    private function convertLocked(Request $request, string $id): JsonResponse
    {
        $db = DB::connection('platform');
        $r = $db->selectOne('select * from demo_requests where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('La solicitud no existe.');
        if ($r->converted_account_id) {
            throw new ApiProblem(409, 'conflict', 'Ya convertida', 'Esta solicitud ya se convirtió en una cuenta.');
        }
        // Lo que falta en la solicitud (el RUC es opcional en la web) se completa en el formulario de conversión.
        $d = $request->validate([
            'ruc' => ['required', 'digits:11'],
            'legal_name' => ['required', 'string', 'min:3', 'max:160'],
            'headcount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'economic_sector' => ['nullable', 'in:'.Sectors::csv()],
            'admin_name' => ['required', 'string', 'min:3', 'max:120'],
            'admin_email' => ['required', 'email:rfc', 'max:160'],
        ], ['ruc.required' => 'Escribe el RUC de la empresa.', 'ruc.digits' => 'El RUC tiene 11 dígitos.', 'legal_name.required' => 'Escribe la razón social.',
            'headcount.required' => 'Indica cuántos trabajadores tiene.']);
        $created = $this->accounts->create([
            'account_type' => 'direct', 'ruc' => $d['ruc'], 'legal_name' => $d['legal_name'], 'trade_name' => $r->company_name,
            'economic_sector' => $d['economic_sector'] ?? $r->economic_sector, 'headcount' => $d['headcount'], 'start' => 'trial',
            'billing_email' => $d['admin_email'], 'notes' => 'Creada desde la solicitud del sitio del '.date('d/m/Y', strtotime((string) $r->created_at)).'.',
            'admin_name' => $d['admin_name'], 'admin_email' => $d['admin_email'],
        ], $request->user()->id);
        $db->transaction(function () use ($db, $request, $id, $r, $created) {
            $db->update("update demo_requests set status = 'converted', converted_account_id = ?, contacted_at = coalesce(contacted_at, now()), updated_by = ? where id = ?",
                [$created['account_id'], $request->user()->id, $id]);
            $db->update("update marketing_leads set status = 'converted', account_id = ?, updated_by = ? where email = lower(?) and deleted_at is null",
                [$created['account_id'], $request->user()->id, $r->email]);
            $this->accounts->audit($request->user()->id, 'demo_request_converted', 'demo_requests', $id, ['account_id' => $created['account_id'], 'company_id' => $created['company_id']]);
        });

        return response()->json(['data' => ['account_id' => $created['account_id'], 'company_id' => $created['company_id'], 'invitation' => $created['invitation']]], 201);
    }

    public function update(Request $request, string $id): Response
    {
        $data = $request->validate([
            // M-WEB §9: … → demo_scheduled → demo_done → won (converted) / lost (discarded); new → spam (fuera de los reportes).
            'status' => ['required', 'in:new,contacted,demo_scheduled,demo_done,converted,discarded,spam'],
            'demo_scheduled_at' => ['nullable', 'required_if:status,demo_scheduled', 'date'],
            'discard_reason' => ['nullable', 'required_if:status,discarded', 'string', 'max:300'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'demo_scheduled_at.required_if' => 'Indica la fecha y hora de la demo.',
            'discard_reason.required_if' => 'Escribe por qué se descarta.',
        ]);

        $db = DB::connection('platform');
        [$mine, $bind] = LeadsController::onlyAssigned($request, 'd');
        $before = $db->selectOne("select d.status from demo_requests d where d.id = ? and d.deleted_at is null{$mine}", [$id, ...$bind]);
        if (! $before) {
            throw ApiProblem::notFound('La solicitud no existe.');
        }
        if ($data['status'] === 'spam' && ! in_array($before->status, ['new', 'spam'], true)) {
            throw new ApiProblem(409, 'conflict', 'No se puede', 'Solo una solicitud nueva se marca como spam; si ya la atendiste, descártala con un motivo.');
        }
        if ($before->status === 'spam' && $data['status'] !== 'spam') {
            throw new ApiProblem(409, 'conflict', 'No se puede', 'Una solicitud marcada como spam ya no cambia de estado.');
        }
        $actor = $request->user()->id;
        $db->transaction(function () use ($db, $data, $id, $actor, $before) {
            $db->update(
                "update demo_requests set status = ?, demo_scheduled_at = case when ? = 'demo_scheduled' then ?::timestamptz else demo_scheduled_at end,
                        discard_reason = case when ? = 'discarded' then ? else null end, notes = ?,
                        contacted_at = case when ? <> 'new' then coalesce(contacted_at, now()) else contacted_at end, updated_by = ?
                  where id = ?",
                [
                    $data['status'], $data['status'], $data['demo_scheduled_at'] ?? null,
                    $data['status'], $data['discard_reason'] ?? null, $data['notes'] ?? null,
                    $data['status'], $actor, $id,
                ]
            );
            if ($before->status !== $data['status']) {
                $this->accounts->audit($actor, 'demo_request_status_changed', 'demo_requests', $id, ['status' => [$before->status, $data['status']]], $data['discard_reason'] ?? null);
            }
        });

        return response()->noContent();
    }
}
