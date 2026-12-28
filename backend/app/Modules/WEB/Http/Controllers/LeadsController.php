<?php

namespace App\Modules\WEB\Http\Controllers;

use App\Core\Auth\PlatformAccess;
use App\Core\Http\ApiProblem;
use App\Core\Support\Csv;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\WEB\Services\AssignmentNotice;
use App\Modules\WEB\Services\LeadRetention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Interesados (leads) del sitio (SCR-WEB-39 y 40): una ficha por correo, alimentada por todos los formularios
 * (hoy: demo, cotización y consulta; luego calculadora, autodiagnóstico, recursos, boletín…).
 *  GET   /internal/site/leads          bandeja con filtros en el cliente
 *  GET   /internal/site/leads/{id}     ficha con consentimientos y línea de tiempo (sus solicitudes)
 *  PATCH /internal/site/leads/{id}     estado, nota y motivo de descarte
 *  POST  /internal/site/leads/assign   WEB-22: asigna (o quita) el responsable a uno o varios leads (solo el Dueño)
 *  GET   /internal/site/leads/export   CSV de todos los leads con la columna de consentimiento comercial (solo el Dueño, RN-WEB-33)
 * RN-WEB-33: Soporte ve y actualiza solo los leads que tiene asignados.
 */
class LeadsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        [$mine, $bind] = self::onlyAssigned($request, 'l');
        $rows = DB::connection('platform')->select(
            "select l.id, l.email, l.full_name, l.company_name, trim(l.ruc) as ruc, l.phone, l.sector, l.source, l.last_source,
                    l.last_activity_at, l.marketing_consent, l.status, l.created_at, l.assigned_to, u.full_name as assigned_name,
                    (select count(*) from demo_requests d where lower(d.email) = l.email and d.deleted_at is null and d.status <> 'spam') as requests
               from marketing_leads l left join users u on u.id = l.assigned_to where l.deleted_at is null{$mine}
              order by (l.status = 'new') desc, l.last_activity_at desc limit 500", $bind
        );

        return response()->json(['data' => $rows, 'team' => self::team()]);
    }

    /** RN-WEB-33: el rol Soporte solo ve lo que tiene asignado; el Dueño (y los roles propios) ven todo. */
    public static function onlyAssigned(Request $request, string $alias): array
    {
        return $request->user()?->platform_role === 'support' ? [" and {$alias}.assigned_to = ?", [$request->user()->id]] : ['', []];
    }

    /** Equipo activo que atiende ventas, para elegir responsable. */
    public static function team(): array
    {
        return array_map(fn ($u) => ['id' => $u->id, 'full_name' => $u->full_name, 'platform_role' => $u->platform_role], PlatformAccess::staffWith('site_sales'));
    }

    public function assign(Request $request, AccountsService $accounts): JsonResponse
    {
        $d = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['uuid'],
            'user_id' => ['nullable', 'uuid'],
        ], ['ids.required' => 'Elige al menos un interesado.']);
        $db = DB::connection('platform');
        if (! empty($d['user_id']) && ! $db->selectOne("select 1 as ok from users where id = ? and is_platform_staff and status = 'active' and deleted_at is null", [$d['user_id']])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige a una persona del equipo de la plataforma.', ['errors' => ['user_id' => ['Elige a una persona del equipo de la plataforma.']]]);
        }
        $new = empty($d['user_id']) ? [] : $db->table('marketing_leads')->whereIn('id', $d['ids'])->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('assigned_to')->orWhere('assigned_to', '<>', $d['user_id']))->orderBy('created_at')->get(['full_name', 'company_name', 'email']);
        $n = $db->table('marketing_leads')->whereIn('id', $d['ids'])->whereNull('deleted_at')->update(['assigned_to' => $d['user_id'] ?? null, 'updated_by' => $request->user()->id]);
        $accounts->audit($request->user()->id, 'leads_assigned', 'marketing_leads', null, ['ids' => $d['ids'], 'assigned_to' => $d['user_id'] ?? null]);
        // M-WEB §10 «Lead asignado»: un correo por asignación con los interesados nuevos para esa persona (hasta 10 en el detalle).
        if (count($new) > 0) {
            $rows = $new->take(10)->map(fn ($l) => [(string) ($l->company_name ?: $l->full_name ?: 'Interesado'), (string) $l->email])->values()->all();
            AssignmentNotice::send($d['user_id'], (string) $request->user()->id, count($new) === 1 ? 'Te asignaron un interesado' : 'Te asignaron '.count($new).' interesados',
                'Quedaron a tu cargo. Contáctalos desde el panel.', $rows, '/plataforma/sitio/interesados');
        }

        return response()->json(['data' => ['updated' => $n]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $db = DB::connection('platform');
        [$mine, $bind] = self::onlyAssigned($request, 'l');
        $l = $db->selectOne(
            "select l.*, v.version_label as privacy_version from marketing_leads l
               left join legal_document_versions v on v.id = l.privacy_version_id
              where l.id = ? and l.deleted_at is null{$mine}",
            [$id, ...$bind]
        ) ?? throw ApiProblem::notFound('El interesado no existe.');
        $row = (array) $l;
        unset($row['ip_hash']);
        $row['timeline'] = $db->select(
            "select 'request' as kind, d.request_type as detail, d.status, d.interest_plan_code, d.message, d.created_at as at
               from demo_requests d where lower(d.email) = ? and d.deleted_at is null
              order by d.created_at desc",
            [$l->email]
        );

        return response()->json(['data' => $row]);
    }

    /** SCR-WEB-40: anonimizar ante una solicitud ARCO (solo el Dueño). Pide el motivo; no se puede deshacer. */
    public function anonymize(Request $request, string $id, LeadRetention $retention): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], [
            'reason.required' => 'Indica la solicitud ARCO (fecha y medio por el que llegó).', 'reason.min' => 'Indica la solicitud ARCO (fecha y medio por el que llegó).']);
        $out = $retention->anonymizeOne($id, $request->user()->id, strip_tags($d['reason']));
        if (($out['leads'] ?? 0) === 0) {
            throw ApiProblem::notFound('El interesado no existe o ya fue anonimizado.');
        }

        return response()->json(['data' => $out]);
    }

    public function update(Request $request, string $id, AccountsService $accounts): Response
    {
        $data = $request->validate([
            'status' => ['required', 'in:new,contacted,qualified,converted,discarded'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'discard_reason' => ['nullable', 'required_if:status,discarded', 'string', 'max:300'],
            'withdraw_marketing' => ['boolean'],
        ], ['discard_reason.required_if' => 'Escribe por qué se descarta.']);
        $db = DB::connection('platform');
        [$mine, $bind] = self::onlyAssigned($request, 'l');
        $l = $db->selectOne("select l.id, l.status, l.marketing_consent from marketing_leads l where l.id = ? and l.deleted_at is null{$mine}", [$id, ...$bind])
            ?? throw ApiProblem::notFound('El interesado no existe.');

        $row = [
            'status' => $data['status'],
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'discard_reason' => $data['status'] === 'discarded' ? trim($data['discard_reason']) : null,
            'updated_by' => $request->user()->id,
        ];
        // La persona pidió no recibir más correos: se registra el retiro del consentimiento (no se puede volver a marcar desde aquí).
        if (! empty($data['withdraw_marketing']) && $l->marketing_consent) {
            $row += ['marketing_consent' => false, 'marketing_consent_withdrawn_at' => now()];
        }
        $db->table('marketing_leads')->where('id', $id)->update($row);
        $accounts->audit($request->user()->id, 'lead_updated', 'marketing_leads', $id, ['status' => [$l->status, $data['status']], 'withdraw_marketing' => isset($row['marketing_consent'])]);

        return response()->noContent();
    }

    /**
     * RN-WEB-33 / SCR-WEB-39: todos los leads con su origen, estado, responsable y la columna de consentimiento comercial (para
     * enviar publicidad solo se usa a quienes dicen «Sí»); cada exportación queda en la bitácora. Opcional ?consent=1: solo con consentimiento.
     */
    public function export(Request $request, AccountsService $accounts): StreamedResponse
    {
        $onlyConsent = $request->boolean('consent');
        $rows = DB::connection('platform')->select(
            "select l.email, l.full_name, l.company_name, trim(l.ruc) as ruc, l.phone, l.source, l.utm_source, l.utm_medium, l.utm_campaign, l.sector, l.status,
                    u.full_name as assigned, (l.marketing_consent and l.marketing_consent_withdrawn_at is null) as consent,
                    to_char(l.marketing_consent_at at time zone 'America/Lima', 'DD/MM/YYYY') as since, to_char(l.created_at at time zone 'America/Lima', 'DD/MM/YYYY') as created
               from marketing_leads l left join users u on u.id = l.assigned_to where l.deleted_at is null"
                .($onlyConsent ? ' and l.marketing_consent and l.marketing_consent_withdrawn_at is null' : '').' order by l.email'
        );
        $accounts->audit($request->user()->id, 'leads_exported', 'marketing_leads', null, ['rows' => count($rows), 'only_consent' => $onlyConsent]);
        $status = ['new' => 'Nuevo', 'contacted' => 'Contactado', 'qualified' => 'Calificado', 'converted' => 'Convertido', 'discarded' => 'Descartado'];

        return response()->streamDownload(function () use ($rows, $status) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Correo', 'Nombre', 'Empresa', 'RUC', 'Teléfono', 'Origen', 'UTM fuente', 'UTM medio', 'UTM campaña', 'Sector', 'Estado', 'Responsable',
                'Consentimiento comercial', 'Aceptó desde', 'Registrado'], ';');
            foreach ($rows as $r) {
                fputcsv($out, Csv::row([$r->email, $r->full_name, $r->company_name, $r->ruc, $r->phone, $r->source, $r->utm_source, $r->utm_medium, $r->utm_campaign, $r->sector,
                    $status[$r->status] ?? $r->status, $r->assigned, $r->consent ? 'Sí' : 'No', $r->consent ? $r->since : '', $r->created]), ';');
            }
            fclose($out);
        }, ($onlyConsent ? 'interesados-con-novedades-' : 'interesados-').now('America/Lima')->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
