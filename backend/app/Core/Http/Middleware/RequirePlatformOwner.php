<?php

namespace App\Core\Http\Middleware;

use App\Core\Auth\PlatformAccess;
use App\Core\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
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
            throw ApiProblem::forbidden('Esta acción es solo para el Dueño de la plataforma. Pídesela a un Dueño.');
        }

        return $next($request);
    }
}
