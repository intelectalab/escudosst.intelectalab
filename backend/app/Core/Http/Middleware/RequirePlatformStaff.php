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
        // Roles propios (Panel › Equipo › Roles): cada sección pide «ver» para consultar y «ver y cambiar» para lo demás.
        $role = (string) $request->user()->platform_role;
        if ($role === 'support' && ! PlatformAccess::supportSiteAllows($request->method(), $request->path(), $request->input('action'))) {
            RequirePlatformOwner::logDenied($request, $role);   // M-WEB criterios 39 y 49: el intento queda en auditoría
            throw ApiProblem::forbidden('Soporte prepara: este cambio del sitio web lo hace el Dueño de la plataforma.');
        }
        if (! PlatformAccess::isBase($role) && ! PlatformAccess::alwaysAllowed($request->path())) {
            $section = PlatformAccess::sectionOf($request->path());
            $level = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) ? 'view' : 'edit';
            if (! PlatformAccess::customAllows($role, $section, $level)) {
                RequirePlatformOwner::logDenied($request, $role);
                throw ApiProblem::forbidden($level === 'view' || $section === null
                    ? 'Tu rol no tiene acceso a esta sección del panel. Pídeselo a un Dueño.'
                    : 'Tu rol solo puede ver esta sección: no puede hacer cambios. Pídeselo a un Dueño.');
            }
        }

        return $next($request);
    }
}
