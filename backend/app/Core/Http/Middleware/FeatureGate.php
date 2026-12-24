<?php

namespace App\Core\Http\Middleware;

use App\Core\Auth\FeatureFlags;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifica que el módulo esté habilitado para la empresa activa según
 * feature_flags (docs/08-api.md §3 «Plan y feature flags»), leídos del caché por empresa (App\Core\Auth\FeatureFlags).
 * Uso en rutas: ->middleware('module:TRB'). Requiere SetTenantContext antes.
 * Rechaza también (403) los módulos fuera de los permitidos a la membresía (App\Core\Auth\Scope::modules()).
 */
class FeatureGate
{
    private const PLAN_NAMES = ['E' => 'Esencial', 'P' => 'Profesional', 'C' => 'Corporativo', 'K' => 'Consultora'];

    /**
     * Módulos que, desactivados por la empresa, quedan en solo lectura en lugar de cerrarse (M-VTA RN-VTA-21: pedidos,
     * comprobantes y participantes se siguen consultando; el catálogo público deja de mostrarse).
     */
    public const READ_ONLY_WHEN_DISABLED = ['VTA'];

    public function handle(Request $request, Closure $next, string $module, string $own = ''): Response
    {
        // M-AUI RN-AUI-08 / docs/05 §4.5: la membresía puede estar limitada a algunos módulos (allowed_modules).
        // «own» marca lo que el auditor externo hace en su propio espacio (sus pedidos y sus notas): no depende de esa lista.
        if ($own !== 'own' || app(CompanyContext::class)->roleCode !== 'external_auditor') {
            Scope::assertModule($module);
        }

        // docs/03 §7: el modo sale del caché por empresa (FeatureFlags); la base solo se consulta para el mensaje de rechazo.
        $mode = FeatureFlags::mode(app(CompanyContext::class)->companyId, $module);

        if ($mode === 'enabled') {
            return $next($request);
        }

        $flag = DB::selectOne('select name, plan_code from modules where code = ?', [$module]);

        if ($mode === 'disabled_by_company' && in_array($module, self::READ_ONLY_WHEN_DISABLED, true)) {
            if ($request->isMethodSafe()) {
                return $next($request);
            }

            throw new ApiProblem(403, 'module_read_only', 'Módulo en solo lectura',
                "{$flag->name} está desactivado por la empresa: lo registrado se puede consultar, pero no cambiar.", ['module' => $module]);
        }

        if ($mode === 'read_only') {
            if ($request->isMethodSafe()) {
                return $next($request);
            }

            throw new ApiProblem(403, 'module_read_only', 'Módulo en solo lectura',
                "{$flag->name} está en solo lectura porque el plan de la empresa ya no lo incluye.",
                ['module' => $module]);
        }

        $planName = self::PLAN_NAMES[$flag?->plan_code] ?? 'superior';

        throw new ApiProblem(403, 'module_not_in_plan', 'El módulo no está incluido en tu plan',
            $mode === 'disabled_by_company'
                ? "{$flag->name} está desactivado por la empresa."
                : (! $flag ? "El módulo {$module} no existe."
                    : (isset(self::PLAN_NAMES[$flag->plan_code]) ? "{$flag->name} requiere el plan {$planName}."
                        : "{$flag->name} es un complemento: solicítalo a EscudoSST para activarlo en tu empresa.")),
            ['module' => $module, 'required_plan' => $flag?->plan_code, 'mode' => $mode]);
    }
}
