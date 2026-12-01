<?php

namespace App\Core\Http\Middleware;

use App\Core\Http\ApiProblem;
use App\Modules\WEB\Services\FormShield;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formularios públicos: a un robot se le responde «recibido» sin guardar nada ni avisar (así no aprende a esquivar
 * la defensa); si el captcha está configurado y falta o no vale, se pide marcarlo de nuevo. Ver FormShield.
 */
class PublicFormShield
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($reason = FormShield::botReason($request)) {
            Log::info('Formulario público descartado como robot', ['path' => $request->path(), 'reason' => $reason]);

            return response()->json(['data' => ['ok' => true]], 201);
        }
        if (! FormShield::captchaOk($request)) {
            $msg = 'Confirma que no eres un robot y vuelve a enviar.';
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['captcha' => [$msg]]]);
        }

        return $next($request);
    }
}
