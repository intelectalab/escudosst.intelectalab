<?php

namespace App\Core\Http\Middleware;

use App\Core\Http\ApiProblem;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sesión de la web en cookie protegida (docs/01 §4 y docs/10 §5 «Cookies HttpOnly, Secure, SameSite=Lax» y §6 «CSRF»).
 *
 * - Al ingresar, si el navegador lo pide (cabecera X-Session-Cookie: 1), el token de la sesión NO va en la respuesta: va
 *   en la cookie escudo_session (HttpOnly, Secure en producción, SameSite=Lax, solo para /api, de sesión: se borra al
 *   cerrar el navegador). El código de la página nunca lo ve, así que un script inyectado no lo puede robar.
 * - Junto a ella va XSRF-TOKEN (legible por la página): cada escritura que llega con la cookie debe traer la cabecera
 *   X-XSRF-TOKEN con el mismo valor (doble envío). Otra página no puede leerla, así que no puede falsificar la petición.
 * - Las apps y servicios que usan su token en la cabecera Authorization (API externa, integraciones, pruebas) siguen
 *   igual: este control solo actúa cuando la sesión viene en la cookie.
 * - Cerrar sesión borra las dos cookies.
 */
class SessionCookie
{
    public const SESSION = 'escudo_session';

    public const XSRF = 'XSRF-TOKEN';

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = (string) $request->cookies->get(self::SESSION, '');
        $viaCookie = false;
        // Los pasos de ingreso (sin sesión todavía) no usan la cookie: una sesión vieja no debe estorbar al entrar.
        $signIn = $request->is('api/v1/auth/login', 'api/v1/auth/mfa/verify', 'api/v1/auth/mfa/email', 'api/v1/auth/worker/activate', 'api/v1/auth/worker/pin-login');
        if ($cookie !== '' && ! $signIn && ! str_contains((string) $request->bearerToken(), '|')) {
            $request->headers->set('Authorization', 'Bearer '.$cookie);
            $viaCookie = true;
            if (! in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                $sent = (string) $request->headers->get('X-XSRF-TOKEN', '');
                $expected = (string) $request->cookies->get(self::XSRF, '');
                if ($expected === '' || ! hash_equals($expected, $sent)) {
                    throw new ApiProblem(419, 'csrf_mismatch', 'Vuelve a cargar la página',
                        'No pudimos confirmar que la acción viene de EscudoSST. Vuelve a cargar la página e inténtalo de nuevo.');
                }
            }
        }

        $response = $next($request);

        if ($request->is('api/v1/auth/logout') || ($viaCookie && $response->getStatusCode() === 401)) {
            return $this->forget($request, $response);
        }
        if ($request->headers->get('X-Session-Cookie') === '1' && $response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            if (is_array($data) && is_string($data['token'] ?? null) && str_contains($data['token'], '|')) {
                $token = $data['token'];
                $data['token'] = null;
                $data['session'] = 'cookie';
                $response->setData($data);
                $secure = $request->isSecure() || app()->environment('production');
                $response->headers->setCookie(Cookie::create(self::SESSION, $token, 0, '/api', null, $secure, true, false, Cookie::SAMESITE_LAX));
                $response->headers->setCookie(Cookie::create(self::XSRF, bin2hex(random_bytes(20)), 0, '/', null, $secure, false, false, Cookie::SAMESITE_LAX));
            }
        }

        return $response;
    }

    private function forget(Request $request, Response $response): Response
    {
        $secure = $request->isSecure() || app()->environment('production');
        $response->headers->setCookie(Cookie::create(self::SESSION, '', 1, '/api', null, $secure, true, false, Cookie::SAMESITE_LAX));
        $response->headers->setCookie(Cookie::create(self::XSRF, '', 1, '/', null, $secure, false, false, Cookie::SAMESITE_LAX));

        return $response;
    }
}
