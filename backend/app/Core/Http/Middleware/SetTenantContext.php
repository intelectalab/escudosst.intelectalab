<?php

namespace App\Core\Http\Middleware;

use App\Core\Auth\ScopeRoutes;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Modules\CTR\ContractorStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Abre una transacción y fija SET LOCAL app.company_id / app.user_id para que
 * RLS filtre todo por la empresa activa (docs/01-arquitectura.md §4 paso 4).
 * Si la respuesta es un error, la transacción se revierte; lo registrado con afterRequest() se guarda igual al final
 * (por ejemplo, el registro de un acceso médico denegado, M-EMO RN-EMO-03 / M-AUD §10).
 */
class SetTenantContext
{
    /** @var list<callable>|null acciones pendientes de la petición en curso (null: no hay petición con contexto) */
    private static ?array $after = null;

    /** Autorización de soporte de la petición en curso (RN-AUD-03), o null si no es una sesión de soporte. */
    private static ?string $grant = null;

    /** RN-AUD-03: en una sesión de soporte, la bitácora marca cada acción con la autorización (app.support_grant_id). */
    private static function supportGrant(string $membershipId): void
    {
        self::$grant = DB::selectOne('select support_access_grant_id as g from memberships where id = ? and is_support_session', [$membershipId])?->g;
        if (self::$grant) {
            DB::select("select set_config('app.support_grant_id', ?, true)", [self::$grant]);
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        $context = app(CompanyContext::class);
        self::$after = [];

        DB::beginTransaction();

        try {
            DbContext::setCompany($context->companyId, local: true);
            DbContext::setUser($request->user()->getAuthIdentifier(), local: true);
            self::supportGrant($context->membershipId);
            // Administrador de contratista: la RLS (rls_*_contractor) también lo limita a su contratista en la base.
            if ($context->roleCode === 'contractor_admin' && ($cid = ContractorStatus::scopedContractorId())) {
                DB::select("select set_config('app.contractor_id', ?, true)", [$cid]);
            }
            // Alcance por sede/área de los registros que llegan por id en la ruta (docs/05 §2).
            ScopeRoutes::check($request);

            $response = $next($request);
        } catch (Throwable $e) {
            DB::rollBack();
            self::runAfter($context->companyId, (string) $request->user()->getAuthIdentifier());
            throw $e;
        }

        if ($response->getStatusCode() >= 400) {
            DB::rollBack();
        } else {
            DB::commit();
        }
        self::runAfter($context->companyId, (string) $request->user()->getAuthIdentifier());

        return $response;
    }

    /**
     * Escritura que debe quedar aunque la petición termine en error: se ejecuta al cerrar la transacción de la petición,
     * en una transacción propia con la misma empresa y usuario. Fuera de una petición con contexto se ejecuta en el momento.
     */
    public static function afterRequest(callable $fn): void
    {
        if (self::$after === null) {
            $fn();

            return;
        }
        self::$after[] = $fn;
    }

    private static function runAfter(?string $companyId, string $userId): void
    {
        $fns = self::$after ?? [];
        self::$after = null;
        if (! $fns) {
            return;
        }
        try {
            DB::transaction(function () use ($fns, $companyId, $userId) {
                DbContext::setCompany($companyId, local: true);
                DbContext::setUser($userId, local: true);
                if (self::$grant) {
                    DB::select("select set_config('app.support_grant_id', ?, true)", [self::$grant]);
                }
                foreach ($fns as $fn) {
                    $fn();
                }
            });
        } catch (Throwable $e) {
            // Nunca cambia la respuesta de la petición, pero queda en el registro técnico (p. ej. un acceso médico denegado
            // que no se pudo anotar, RN-EMO-03).
            report($e);
        }
    }
}
