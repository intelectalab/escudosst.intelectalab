<?php

namespace App\Core\Http\Middleware;

use App\Core\Auth\PlatformAccess;
use App\Core\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acciones reservadas al Dueño de la plataforma (docs/05 §4: permisos especiales). Soporte prepara, pero no
 * aprueba, publica, exporta ni administra el equipo. Va después de «platform».
 */
class RequirePlatformOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = (string) $request->user()?->platform_role;
        // Un rol propio con «ver y cambiar» en la sección también puede (publicar, exportar o cambiar en esa sección);
        // el equipo y sus roles quedan solo para el Dueño (esas rutas no son una sección: sectionOf devuelve null).
        $custom = $role !== '' && ! PlatformAccess::isBase($role) && PlatformAccess::customAllows($role, PlatformAccess::sectionOf($request->path()), 'edit');
        if ($role !== 'owner' && ! $custom) {
            self::logDenied($request, $role);
            throw ApiProblem::forbidden('Esta acción es solo para el Dueño de la plataforma. Pídesela a un Dueño.');
        }

        return $next($request);
    }

    /**
     * M-WEB criterios 39 y 49: el intento rechazado (exportar leads o métricas, enviar el boletín, publicar…) queda en
     * auditoría con quién, qué ruta y desde dónde. Si la auditoría falla, la respuesta sigue siendo 403.
     */
    public static function logDenied(Request $request, string $role, string $action = 'platform_action_denied'): void
    {
        try {
            DB::connection('platform')->insert(
                "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
                 values (null, ?, ?, 'user', ?, ?, 'route', null, ?::jsonb, ?::inet, ?)",
                [$request->user()?->id, 'platform_'.($role ?: 'unknown'), $action, str_contains($request->path(), '/site/') ? 'WEB' : 'SUS',
                    json_encode(['method' => $request->method(), 'path' => '/'.$request->path()], JSON_UNESCAPED_UNICODE), $request->ip(), mb_substr((string) $request->userAgent(), 0, 300)]
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
