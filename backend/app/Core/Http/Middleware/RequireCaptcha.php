<?php

namespace App\Core\Http\Middleware;

use App\Core\Http\ApiProblem;
use App\Modules\WEB\Services\FormShield;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Captcha en los ingresos y compras sin sesión (docs/08-api.md §10 y 10 §7): activación del trabajador, carrito,
 * pedido y pago de cursos. A diferencia de los formularios de captación (PublicFormShield) no se finge «recibido»:
 * si el captcha está configurado y falta o no vale, se pide marcarlo de nuevo. Sin clave configurada no se exige.
 */
class RequireCaptcha
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! FormShield::captchaOk($request)) {
            $msg = 'Confirma que no eres un robot y vuelve a enviar.';
            throw new ApiProblem(403, 'captcha_failed', 'Falta confirmar que no eres un robot', $msg, ['errors' => ['captcha' => [$msg]]]);
        }

        return $next($request);
    }
}
