<?php

namespace App\Core\Http\Middleware;

use App\Modules\AUL\Scorm\ContentDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * DA-71: el dominio de los paquetes SCORM solo responde las rutas de los paquetes, y esas rutas no responden en el dominio del
 * sistema. Así el contenido de un tercero nunca comparte dirección con la sesión de una persona.
 */
class IsolateContentDomain
{
    public const PREFIX = 'api/v1/public/scorm';

    public function handle(Request $request, Closure $next): Response
    {
        $content = $request->is(self::PREFIX.'/*');
        try {
            $host = ContentDomain::host();
        } catch (Throwable) {
            $host = null;   // sin base o sin caché, el resto del sistema responde (o falla) por su cuenta
        }
        if ($content !== ($host !== null && strtolower($request->getHost()) === $host)) {
            return response('', 404);
        }
        if ($content) {
            // Nada de lo que llegue como sesión se usa aquí.
            $request->cookies->replace([]);
            $request->headers->remove('Authorization');
            $request->headers->remove('Cookie');
        }

        return $next($request);
    }
}
