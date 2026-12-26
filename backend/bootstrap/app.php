<?php

use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\AuditExports;
use App\Core\Http\Middleware\FeatureGate;
use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\IsolateContentDomain;
use App\Core\Http\Middleware\NoStore;
use App\Core\Http\Middleware\PublicFormShield;
use App\Core\Http\Middleware\RequireCaptcha;
use App\Core\Http\Middleware\RequirePermission;
use App\Core\Http\Middleware\RequirePlatformOwner;
use App\Core\Http\Middleware\RequirePlatformStaff;
use App\Core\Http\Middleware\ResolveCompany;
use App\Core\Http\Middleware\ScanUploads;
use App\Core\Http\Middleware\SessionCookie;
use App\Core\Http\Middleware\SetTenantContext;
use App\Core\Http\Middleware\ThrottlePerRoute;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'module' => FeatureGate::class,
            'permission' => RequirePermission::class,
            'platform' => RequirePlatformStaff::class,
            'platform.owner' => RequirePlatformOwner::class,
            'form.shield' => PublicFormShield::class,
            'captcha' => RequireCaptcha::class,
            'no.store' => NoStore::class,
            'throttle' => ThrottlePerRoute::class,   // un contador por ruta, no uno para todas
        ]);

        // La API no redirige a una pantalla de inicio de sesión (no existe): responde 401 en problem+json aunque el
        // cliente no envíe «Accept: application/json». Antes eso terminaba en un error 500.
        // Detrás del nginx del servidor: la IP real del visitante viene en X-Forwarded-For. Solo se confía en proxies de
        // la red local o de Docker (sin esto, todos los visitantes compartirían la IP del proxy y su límite anti-abuso).
        $middleware->trustProxies(
            at: ['127.0.0.1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );
        // DA-71: el dominio de los paquetes SCORM solo responde paquetes, y los paquetes solo se abren ahí.
        $middleware->append(IsolateContentDomain::class);
        // docs/08 §8: Idempotency-Key en los POST (si la trae, repetir la misma petición devuelve la respuesta original).
        // docs/10 §5: la sesión de la web llega en una cookie protegida con su token CSRF (antes de autenticar).
        $middleware->prependToGroup('api', SessionCookie::class);
        $middleware->appendToGroup('api', Idempotency::class);
        $middleware->appendToGroup('api', ScanUploads::class);   // docs/10 §6: antivirus
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');

        // Empresa activa: valida membresía y fija RLS (docs/01-arquitectura.md §4).
        $middleware->group('company', [
            ResolveCompany::class,
            SetTenantContext::class,
            // M-AUD RN-AUD-05: cada exportación (Excel, PDF, imprimible) queda en la bitácora con filtros y filas.
            AuditExports::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Errores de la API en problem+json y en español (docs/08-api.md §7).
        $isApi = fn (Request $request) => $request->is('api/*');

        // Un 4xx (no existe, sin permiso, datos inválidos) es una respuesta esperada, no un error del sistema: no se
        // registra en el log, así los errores reales (5xx) no se pierden entre el ruido.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof ApiProblem && $e->status < 500);

        $exceptions->render(function (ApiProblem $e, Request $request) {
            // Un «no permitido» dice qué rol sí hace la acción (App\Core\Auth\RoleHint).
            return RoleHint::enrich($e, $request)->toResponse((string) Str::ulid());
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiProblem::unauthenticated()->toResponse((string) Str::ulid());
            }
        });

        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiProblem::make(422, 'validation_failed', 'Revisa los datos ingresados', null,
                    ['errors' => $e->errors()], (string) Str::ulid());
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiProblem::make(429, 'rate_limited', 'Demasiados intentos',
                    'Espera un momento antes de volver a intentarlo.', [], (string) Str::ulid())
                    ->withHeaders($e->getHeaders());
            }
        });

        $exceptions->render(function (NotFoundHttpException|MethodNotAllowedHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiProblem::notFound()->toResponse((string) Str::ulid());
            }
        });

        // docs/09 §4: si la base médica no responde, los módulos médicos dicen «Temporalmente no disponible» (503) y el
        // resto de la aplicación sigue funcionando.
        $exceptions->render(function (QueryException $e, Request $request) use ($isApi) {
            if ($isApi($request) && $e->getConnectionName() === 'medical'
                && (str_starts_with((string) $e->getCode(), '08') || preg_match('~could not connect|connection refused|could not translate host|server closed the connection|timeout expired|no connection to the server~i', $e->getMessage()))) {
                $traceId = (string) Str::ulid();
                logger()->error('Base médica no disponible: '.$e->getMessage(), ['trace_id' => $traceId]);

                return ApiProblem::make(503, 'medical_unavailable', 'Temporalmente no disponible',
                    'La información médica no está disponible en este momento. Inténtalo de nuevo en unos minutos; el resto del sistema funciona con normalidad.', [], $traceId)
                    ->withHeaders(['Retry-After' => '60']);
            }
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if ($isApi($request) && ! config('app.debug') && ! $e instanceof HttpExceptionInterface) {
                // Nunca trazas ni SQL al cliente; el trace_id permite buscar el caso en los logs.
                $traceId = (string) Str::ulid();
                logger()->error($e->getMessage(), ['trace_id' => $traceId, 'exception' => $e]);

                return ApiProblem::make(500, 'server_error', 'Ocurrió un error inesperado', null, [], $traceId);
            }
        });
    })->create();
