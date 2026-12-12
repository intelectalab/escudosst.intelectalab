<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\RoleTemplatesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Panel del Dueño › Roles de las empresas: permisos predeterminados de cada rol base (M-USR). */
class RoleTemplatesController extends Controller
{
    public function index(RoleTemplatesService $svc): JsonResponse
    {
        return response()->json(['data' => $svc->overview()]);
    }

    public function update(Request $request, string $code, RoleTemplatesService $svc): JsonResponse
    {
        $d = $request->validate(['permissions' => ['required', 'array'], 'permissions.*' => ['string', 'max:120'], 'reason' => ['required', 'string', 'min:5', 'max:500']],
            ['reason.required' => 'Escribe el motivo del cambio: queda en la bitácora.', 'reason.min' => 'Escribe el motivo del cambio (al menos 5 letras).']);

        return response()->json(['data' => $svc->update($code, $d['permissions'], trim($d['reason']), (string) $request->user()->id)]);
    }
}
