<?php

namespace App\Core\Http\Middleware;

use App\Core\Auth\PlatformAccess;
use App\Core\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Solo personal de la plataforma (users.is_platform_staff) entra al panel interno /internal
 * (docs/08-api.md §16). Para ellos el MFA es obligatorio en el ingreso.
 * Lo reservado al Dueño (aprobar, publicar, exportar, equipo) lleva además «platform.owner». Los roles propios se
 * revisan aquí por sección (App\Core\Auth\PlatformAccess).
 */
class RequirePlatformStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_platform_staff || $request->user()->status === 'disabled') {
            throw ApiProblem::forbidden('Esta sección es solo para el equipo de EscudoSST.');
        }
        $role = (string) $request->user()->platform_role;
        if ($role === 'owner' || PlatformAccess::alwaysAllowed($request->path())) {
            return $next($request);
        }
        $read = PlatformAccess::isRead($request->method());
        $sections = PlatformAccess::sectionsOf($request->path(), $request->method());
        // Soporte: sus secciones y, del sitio web, lo que atiende o prepara. Roles propios: «ver» para consultar y «ver y cambiar» para lo demás.
        $ok = $role === 'support'
            ? PlatformAccess::supportAllows($request->method(), $request->path(), $request->input('action'))
            : PlatformAccess::customAllows($role, $sections, $read ? 'view' : 'edit');
        if (! $ok) {
            RequirePlatformOwner::logDenied($request, $role);   // M-WEB criterios 39 y 49: el intento queda en auditoría
            $sees = $role === 'support' ? PlatformAccess::supportAllows('GET', $request->path(), null) : PlatformAccess::customAllows($role, $sections, 'view');
            throw ApiProblem::forbidden(match (true) {
                $read || ! $sees => 'Esta sección no es parte de tu rol. Si la necesitas, pídesela a un Dueño.',
                $role === 'support' => 'Soporte prepara: este cambio lo hace el Dueño de la plataforma.',
                default => 'Tu rol solo puede ver esta sección: no puede hacer cambios. Pídeselo a un Dueño.',
            });
        }

        return $next($request);
    }
}
