<?php

namespace App\Modules\SUS\Http\Controllers;

use App\Core\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * RN-SUS-02 / criterio 1: el Dueño de la plataforma da o quita una excepción (override) de un módulo a una empresa, por encima
 * de su plan y complementos. La excepción vale hasta su fecha (o sin fecha) y refresh_feature_flags la respeta; al quitarla, el
 * módulo vuelve a lo que da el plan (si el plan no lo incluye queda en solo lectura). Cada cambio queda en audit_logs.
 *
 *  PUT    /internal/companies/{company}/modules/{module}/override {mode, reason, valid_until?}
 *  DELETE /internal/companies/{company}/modules/{module}/override {reason}
 */
class ModuleOverridesController extends Controller
{
    public function __construct(private readonly AccountsService $accounts) {}

    public function update(Request $request, string $company, string $module): JsonResponse
    {
        $d = $request->validate([
            'mode' => ['required', 'in:enabled,read_only,locked'],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
            'valid_until' => ['nullable', 'date', 'after:today'],
        ], ['reason.required' => 'Indica el motivo de la excepción.', 'reason.min' => 'Indica el motivo de la excepción.', 'valid_until.after' => 'La fecha de fin debe ser futura.']);
        $flag = $this->flag($company, $module);
        $p = DB::connection('platform');
        $p->update("update feature_flags set mode = ?, source = 'override', reason = ?, valid_from = now(), valid_until = ?, set_by = ?, company_enabled = true, updated_at = now()
                     where id = ?", [$d['mode'], $d['reason'], $d['valid_until'] ?? null, (string) auth()->id(), $flag->id]);
        \App\Core\Auth\FeatureFlags::forget($company);
        $this->accounts->audit((string) auth()->id(), 'module_override_set', 'feature_flags', $flag->id,
            ['company_id' => $company, 'module' => strtoupper($module), 'before' => ['mode' => $flag->mode, 'source' => $flag->source], 'mode' => $d['mode'], 'valid_until' => $d['valid_until'] ?? null], $d['reason']);

        return response()->json(['data' => $this->row($flag->id)]);
    }

    public function destroy(Request $request, string $company, string $module): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']], ['reason.required' => 'Indica por qué se quita la excepción.', 'reason.min' => 'Indica por qué se quita la excepción.']);
        $flag = $this->flag($company, $module);
        if ($flag->source !== 'override') {
            throw new ApiProblem(409, 'conflict', 'Sin excepción', 'Ese módulo no tiene una excepción para quitar.');
        }
        $p = DB::connection('platform');
        // Sin la marca de excepción, refresh_feature_flags recalcula el modo desde el plan y los complementos.
        $p->update("update feature_flags set source = 'plan', reason = null, valid_until = null, set_by = ?, updated_at = now() where id = ?", [(string) auth()->id(), $flag->id]);
        $p->select('select refresh_feature_flags(?)', [$company]);
        \App\Core\Auth\FeatureFlags::forget($company);
        $this->accounts->audit((string) auth()->id(), 'module_override_removed', 'feature_flags', $flag->id,
            ['company_id' => $company, 'module' => strtoupper($module), 'before' => ['mode' => $flag->mode]], $d['reason']);

        return response()->json(['data' => $this->row($flag->id)]);
    }

    private function flag(string $company, string $module): object
    {
        return DB::connection('platform')->selectOne('select id, mode, source from feature_flags where company_id = ? and module_code = ? and deleted_at is null', [$company, strtoupper($module)])
            ?? throw ApiProblem::notFound('La empresa no tiene ese módulo en su catálogo.');
    }

    private function row(string $id): ?object
    {
        return DB::connection('platform')->selectOne('select module_code as code, mode, source, reason, valid_until from feature_flags where id = ?', [$id]);
    }
}
