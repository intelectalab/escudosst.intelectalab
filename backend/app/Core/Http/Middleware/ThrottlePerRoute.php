<?php

namespace App\Core\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Límite de uso «throttle:N,minutos» con un contador por ruta. El de Laravel lleva un solo contador por persona (o por IP
 * sin sesión) para todas las rutas: abrir otras páginas públicas gastaba los envíos del reporte por QR o del voto, y varias
 * personas en la misma red recibían «demasiados intentos» sin haberse pasado. La llave usa el patrón de la ruta, no la
 * dirección escrita: cambiar el código de la dirección no da intentos nuevos. Los límites con nombre no cambian.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();

        return parent::resolveRequestSignature($request).':'.sha1(implode('|', $route?->methods() ?? []).' '.($route?->uri() ?? ''));
    }
}
