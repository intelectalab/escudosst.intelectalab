<?php

namespace App\Modules\VUL;

use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\TRB\WorkerHealthController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /auth/reauth (docs/08 §9): re-autenticación para leer datos médicos, en una sola ruta para todos los módulos.
 *  - Personal de la empresa: contraseña + código de la app de autenticación (o de recuperación) + motivo (MedicalAccess).
 *  - Trabajador en su app: su PIN (o su contraseña si tiene una).
 * Devuelve {reauth_token, reauth_id, expires_at}; el token va luego en la cabecera X-Reauth-Token. Las rutas de cada módulo
 * (/emo/reauth, /vmd/reauth…, /me/worker/health/reauth) siguen igual.
 */
class ReauthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (app(CompanyContext::class)->roleCode === 'worker') {
            $data = app(WorkerHealthController::class)->reauth($request)->getData(true)['data'];
        } else {
            // Los permisos médicos se revisan en cada lectura (cada módulo pide el suyo).
            $data = MedicalAccess::reauth($request, null);
        }

        return response()->json(['data' => ['reauth_token' => $data['reauth_id']] + $data]);
    }
}
