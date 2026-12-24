<?php

namespace App\Modules\DSH\Http;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\DSH\Services\PersonalHome;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Inicio de los roles sin tablero (App\Modules\DSH\Services\PersonalHome):
 *  GET /dsh/home/mine    su bloque; role en null para cualquier otro rol
 *  GET /dsh/home/codes   solo contratista: el QR de cada persona suya, para enviárselo (queda en la bitácora)
 */
class PersonalHomeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $role = (new PersonalHome((string) $request->user()->id))->for(app(CompanyContext::class)->roleCode);

        return response()->json(['data' => ['role' => $role]])->header('Cache-Control', 'no-store, private');
    }

    public function codes(Request $request): JsonResponse
    {
        $ctx = app(CompanyContext::class);
        if ($ctx->roleCode !== 'contractor_admin') {
            throw ApiProblem::forbidden('Los códigos se envían desde el inicio del contratista.');
        }
        $codes = (new PersonalHome((string) $request->user()->id))->codes();
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes) values (?, ?, ?, 'user', 'export', 'FOT', 'memberships', ?, ?::jsonb)",
            [$ctx->companyId, (string) $request->user()->id, $ctx->roleCode, $ctx->membershipId, json_encode(['qr_links' => count($codes)])]);

        return response()->json(['data' => $codes])->header('Cache-Control', 'no-store, private');
    }
}
