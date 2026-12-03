<?php

namespace App\Modules\TEN;

use App\Core\Http\Middleware\FeatureGate;
use App\Core\Support\CompanySettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ajustes de la empresa para datos que la ficha deja a su criterio (App\Core\Support\CompanySettings):
 *  GET /company-settings/{módulo}   ajustes del módulo que el rol ve, con su valor (null = sin fijar)
 *  PUT /company-settings/{clave}    {value}  fija o borra (null) el valor; solo con el permiso del ajuste; queda en la bitácora
 * El módulo debe estar habilitado en el plan de la empresa.
 */
class CompanySettingsController extends Controller
{
    public function index(Request $request, string $module): JsonResponse
    {
        $module = strtoupper($module);
        $this->gate($request, $module);

        return response()->json(['data' => CompanySettings::forModule($module)]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $def = CompanySettings::DEFS[$key] ?? throw \App\Core\Http\ApiProblem::notFound('Ese ajuste no existe.');
        $this->gate($request, $def['module']);
        $request->validate(['value' => ['present']], ['value.present' => 'Envía el valor (o vacío para quitarlo).']);

        return response()->json(['data' => ['key' => $key, 'value' => CompanySettings::set($key, $request->input('value'))]]);
    }

    private function gate(Request $request, string $module): void
    {
        app(FeatureGate::class)->handle($request, fn () => response()->noContent(), $module);
    }
}
