<?php

namespace App\Modules\TRB;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Portal del trabajador (app /mi), historias pendientes del grupo 2:
 *  GET  /me/worker/documents                 TRB-04: documentos de su legajo con su vigencia (M-TRB: trb.worker_documents.view)
 *  GET  /me/worker/documents/{id}/file       el archivo de uno de sus documentos (solo los suyos)
 *  GET  /me/worker/privacy                   SEC-03: texto vigente del consentimiento, sus consentimientos y sus solicitudes ARCO
 *  POST /me/worker/consents                  SEC-03: da o retira su consentimiento {consent_type, granted}
 *  POST /me/worker/arco                      SEC-03: solicitud ARCO {request_type, description} (las reglas de ARCO ponen el plazo)
 *  GET  /me/worker/permits                   PTR-04: PETAR vigentes en los que está autorizado (ejecutor, líder o cuadrilla)
 * Solo ve lo suyo: el trabajador se toma de la sesión (WorkerSelf), nunca de un parámetro.
 */
class WorkerPortalController extends Controller
{
    /** Consentimientos que el trabajador puede dar o retirar desde la app (worker_consents.consent_type). */
    private const CONSENTS = ['data_processing', 'health_data', 'image_use', 'whatsapp'];

    public function documents(): JsonResponse
    {
        $w = WorkerSelf::row();
        $rows = DB::select(
            "select d.id, d.document_kind, d.title, d.issued_on, d.expires_on, d.status, d.file_id is not null as has_file,
                    case when d.expires_on is null then 'valid' when d.expires_on < current_date then 'expired'
                         when d.expires_on <= current_date + 30 then 'expiring' else 'valid' end as validity
               from worker_documents d where d.worker_id = ? and d.deleted_at is null order by d.expires_on nulls last, d.title", [$w->id]);

        return response()->json(['data' => $rows]);
    }

    public function documentFile(string $id): mixed
    {
        $w = WorkerSelf::row();
        $f = Str::isUuid($id) ? DB::selectOne(
            'select f.bucket, f.object_key, f.mime_type, f.original_name from worker_documents d join files f on f.id = d.file_id and f.deleted_at is null
              where d.id = ? and d.worker_id = ? and d.deleted_at is null', [$id, $w->id]) : null;
        if (! $f || ! app(FileStorage::class)->exists($f->bucket, $f->object_key)) {
            throw ApiProblem::notFound('Ese documento no está en tu legajo.');
        }
        $name = preg_replace('/[^\w.\- ]+/u', '_', (string) $f->original_name);

        return response(app(FileStorage::class)->get($f->bucket, $f->object_key), 200, ['Content-Type' => $f->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$name.'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function privacy(): JsonResponse
    {
        $w = WorkerSelf::row();
        $consents = DB::select(
            'select distinct on (consent_type) consent_type, granted, granted_at, method, revoked_at
               from worker_consents where worker_id = ? and deleted_at is null order by consent_type, granted_at desc', [$w->id]);
        $arco = DB::select(
            'select id, request_type, description, status, received_at, due_on, resolution, resolved_at from arco_requests
              where worker_id = ? and deleted_at is null order by received_at desc limit 50', [$w->id]);
        $t = WorkerConsentController::current();

        return response()->json(['data' => ['text' => $t['text'], 'text_version' => $t['version'], 'to_confirm' => $t['to_confirm'], 'consents' => $consents, 'arco' => $arco]]);
    }

    public function consent(Request $request): JsonResponse
    {
        $d = $request->validate([
            'consent_type' => ['required', 'in:'.implode(',', self::CONSENTS)],
            'granted' => ['required', 'boolean'],
        ], ['consent_type.in' => 'Ese consentimiento no se gestiona desde la app.']);
        $w = WorkerSelf::row();
        $ctx = app(CompanyContext::class);
        $uid = (string) auth()->id();
        $active = DB::selectOne('select id from worker_consents where worker_id = ? and consent_type = ? and granted and revoked_at is null and deleted_at is null
                                  order by granted_at desc limit 1', [$w->id, $d['consent_type']]);
        if ($d['granted']) {
            if ($active) {
                return $this->privacy();
            }
            $t = WorkerConsentController::current();
            $id = DB::selectOne(
                "insert into worker_consents (company_id, worker_id, consent_type, text_version, text_sha256, granted, granted_at, method, ip, created_by, updated_by)
                 values (?, ?, ?, ?, decode(?, 'hex'), true, now(), 'app_signature', ?::inet, ?, ?) returning id",
                [$ctx->companyId, $w->id, $d['consent_type'], $t['version'], $t['sha256'], $request->ip(), $uid, $uid])->id;
        } else {
            if (! $active) {
                return $this->privacy();
            }
            // Retirar no borra la constancia: queda con la fecha y el motivo (Ley 29733).
            DB::update("update worker_consents set revoked_at = now(), revocation_reason = 'Retirado por el trabajador desde la app', updated_by = ?, updated_at = now() where id = ?",
                [$uid, $active->id]);
            $id = $active->id;
        }
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
                    values (?, ?, ?, 'user', ?, 'TRB', 'workers', ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, $uid, $ctx->roleCode, $d['granted'] ? 'worker_consent_recorded' : 'worker_consent_revoked', $w->id,
                json_encode(['consent' => $id, 'type' => $d['consent_type'], 'granted' => (bool) $d['granted'], 'method' => 'app_signature'], JSON_UNESCAPED_UNICODE),
                $request->ip(), mb_substr((string) $request->userAgent(), 0, 300)]);

        return $this->privacy();
    }

    public function arco(Request $request, RecordsService $records): JsonResponse
    {
        $d = $request->validate([
            'request_type' => ['required', 'in:access,rectification,cancellation,opposition,portability'],
            'description' => ['required', 'string', 'min:5', 'max:2000'],
        ], ['description.required' => 'Cuenta qué necesitas.', 'description.min' => 'Cuenta qué necesitas (al menos unas palabras).']);
        WorkerSelf::row();
        // Las reglas de ARCO (PrivacyRules) toman al trabajador de la sesión, el canal «app» y el plazo del parámetro.
        $res = Registry::resource('TRB', 'arco_requests');
        $records->authorize($res, 'create');
        $records->create($res, $d);

        return $this->privacy();
    }

    public function permits(): JsonResponse
    {
        if (! WorkerSelf::usable('PTR')) {
            return response()->json(['data' => []]);
        }
        $w = WorkerSelf::row();
        $rows = DB::select(
            "select p.id, p.code, p.status, p.work_description, p.location_text, p.valid_from, p.valid_until, p.suspended_reason, s.name as site, t.name as permit_type,
                    case when p.executor_leader_worker_id = ? then 'leader' else coalesce((select c->>'role' from jsonb_array_elements(case when jsonb_typeof(p.crew) = 'array' then p.crew else '[]'::jsonb end) c
                         where c->>'worker_id' = ?::text limit 1), 'crew') end as my_role
               from work_permits p left join sites s on s.id = p.site_id left join permit_types t on t.id = p.permit_type_id
              where p.deleted_at is null and p.status in ('approved', 'active', 'suspended')
                and (p.executor_leader_worker_id = ? or exists (select 1 from jsonb_array_elements(case when jsonb_typeof(p.crew) = 'array' then p.crew else '[]'::jsonb end) c
                                                                where c->>'worker_id' = ?::text))
              order by p.valid_from desc", [$w->id, $w->id, $w->id, $w->id]);

        return response()->json(['data' => $rows]);
    }
}
