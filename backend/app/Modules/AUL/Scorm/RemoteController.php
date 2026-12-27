<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Support\LegalParams;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\AUL\AulController;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo que envían por internet los paquetes cmi5, xAPI y AICC, solo en el dominio aislado (ESC-AUL-T06, RN-AUL-47, 49 y 52):
 *  ANY  /public/scorm/{token}/_xapi/{run}/{recurso}   statements, activities/state, about y fetch (cmi5)
 *  POST /public/scorm/{token}/_aicc/{run}             HACP de AICC
 * Sin sesión ni cookies: el permiso va en la dirección, dice de qué matrícula, lección e intento es y se revisa en cada envío.
 */
class RemoteController extends Controller
{
    private const MAX_BODY = 1048576;

    private const MAX_LIST = 100;

    public function __construct(private AccountsService $accounts) {}

    public function xapi(Request $request, string $token, string $run, string $resource): Response
    {
        $t = $this->token($token, $run);
        if ($t === null) {
            return $this->text(403, 'El permiso venció. Cierra el contenido y vuelve a abrirlo.');
        }
        $method = $request->getMethod() === 'HEAD' ? 'GET' : $request->getMethod();
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY) {
            return $this->text(413, 'El envío es demasiado grande.');
        }
        if ($resource === 'about') {
            return $this->json(200, ['version' => [Xapi::VERSION]]);
        }
        if ($resource === 'fetch') {
            // cmi5: se entrega una sola vez. La credencial no abre nada por sí sola: el permiso es el de la dirección.
            return $method !== 'POST' ? $this->text(405, '') : (Cache::add('aul:cmi5-fetch:'.$t['s'], 1, RunToken::CONTENT_SECONDS) ? $this->json(200, ['auth-token' => base64_encode('aula:'.$t['s'])])
                : $this->json(200, ['error-code' => '1', 'error-text' => 'La credencial ya se entregó.']));
        }
        $version = (string) $request->header('X-Experience-API-Version', '1.0');
        if (! str_starts_with($version, '1.0')) {
            return $this->text(400, 'El aula recibe declaraciones de la versión 1.0 de xAPI.');
        }
        $q = $request->query();
        if ($resource === 'statements' && in_array($method, ['POST', 'PUT'], true)) {
            $data = json_decode($body);
            $list = $data instanceof stdClass ? [$data] : (is_array($data) ? $data : null);
            if (! $list || count($list) > self::MAX_LIST) {
                return $this->text(400, 'El envío no trae declaraciones que se puedan leer.');
            }
            if ($method === 'PUT') {
                if (count($list) !== 1 || ! is_string($q['statementId'] ?? null) || ! $list[0] instanceof stdClass || (isset($list[0]->id) && $list[0]->id !== $q['statementId'])) {
                    return $this->text(400, 'Falta el identificador de la declaración.');
                }
                $list[0]->id = $q['statementId'];
            }
            [$code, $out] = $this->inside($t, true, fn (array $x) => Xapi::receive($x, $list));

            return is_string($out) ? $this->text($code, $out) : ($method === 'PUT' ? $this->text(204, '') : $this->json($code, $out));
        }
        if ($resource === 'statements') {
            return $this->json(200, ['statements' => [], 'more' => '']);   // el aula guarda; no se consulta desde el contenido
        }
        if ($resource === 'activities/state' && in_array($method, ['GET', 'PUT', 'POST', 'DELETE'], true)) {
            $out = $this->inside($t, $method !== 'GET', fn (array $x) => Xapi::state($x, $method, $q, $body, (string) $request->header('Content-Type', 'application/json')));

            return $this->respond($out[0], $out[2] ?? $out[1], isset($out[2]) ? $out[1] : 'text/plain');
        }

        // Perfiles de la actividad y de la persona: no hay ninguno y no se guardan.
        return $this->text($method === 'GET' ? 404 : 403, '');
    }

    public function aicc(Request $request, string $token, string $run): Response
    {
        $t = $this->token($token, $run);
        if ($t === null) {
            return $this->text(200, Aicc::reply(3, 'El permiso vencio'));
        }
        if (strlen($request->getContent()) > self::MAX_BODY) {
            return $this->text(200, Aicc::reply(1, 'Envio demasiado grande'));
        }
        // Tal como llegó: los datos de pausa no se pueden recortar.
        parse_str($request->getContent(), $form);
        $f = array_change_key_case(array_filter($form, 'is_string'));
        $command = strtolower(trim($f['command'] ?? ''));
        if (! in_array($command, ['getparam', 'putparam', 'exitau'], true)) {
            // Los demás envíos (comentarios, respuestas, objetivos) son opcionales en el estándar.
            return $this->text(200, str_starts_with($command, 'put') ? Aicc::reply(0, 'Successful') : Aicc::reply(1, 'Invalid Command'));
        }
        $out = $this->inside($t, $command !== 'getparam', function (array $x) use ($command, $f) {
            $cmi = Runtime::cmi($x['p'], $x['r'] ?? Runtime::blank());
            if ($command === 'getparam') {
                return [200, Aicc::reply(0, 'Successful', Aicc::data($cmi, $x['part']['vendor'] ?? null))];
            }
            if ($x['e'] !== null) {
                $set = Runtime::parse($x['p'], $x['r'], Aicc::merge($cmi, $command === 'putparam' ? ($f['aicc_data'] ?? '') : ''), false);
                if ($set === null) {
                    return [409, 'Datos no validos'];
                }
                Runtime::settle($x['e'], $x['l'], $x['p'], $x['r'], $command === 'exitau' ? array_diff_key($set, ['exit_mode' => 1]) : $set, (string) $x['user']);
            }

            return [200, Aicc::reply(0, 'Successful')];
        });

        return $this->text(200, $out[0] === 200 ? $out[1] : Aicc::reply(3, 'No se guardo'));
    }

    /** @return ?array<string, mixed> */
    private function token(string $token, string $run): ?array
    {
        $c = RunToken::read('content', $token);
        $t = RunToken::read('remote', $run);

        return $c && $t && $c['c'] === $t['c'] && $c['p'] === $t['p'] ? $t : null;
    }

    /**
     * Ejecuta dentro de la empresa del permiso. Si escribe, revisa que el permiso siga en uso, la matrícula activa y la lección abierta (RN-AUL-49).
     *
     * @param  array<string, mixed>  $t
     * @param  callable(array<string, mixed>): array<int, mixed>  $fn
     * @return array<int, mixed> código y respuesta
     */
    private function inside(array $t, bool $write, callable $fn): array
    {
        return $this->accounts->withCompany((string) $t['c'], function () use ($t, $write, $fn) {
            DbContext::setUser($t['u'] ?? null, local: true);
            $p = DB::selectOne('select * from scorm_packages where id = ? and deleted_at is null', [$t['p']]);
            if (! $p) {
                return [403, 'El paquete ya no está disponible.'];
            }
            $x = ['p' => $p, 'part' => RunLink::part($p, (string) $t['q']), 'e' => null, 'l' => null, 'r' => null, 'actor' => 'p-prueba', 'registration' => RunLink::registration($p->id, 'prueba', 1), 'session' => (string) $t['s'], 'user' => null];
            if (! isset($t['e'])) {
                return $fn(['r' => Runtime::blank()] + $x);
            }
            $e = DB::selectOne('select * from course_enrollments where id = ? and deleted_at is null for update', [$t['e']]);
            $l = DB::selectOne("select * from course_lessons where id = ? and lesson_type = 'scorm' and deleted_at is null", [$t['l']]);
            $r = DB::selectOne('select * from scorm_tracking where id = ? and enrollment_id = ? and lesson_id = ? and deleted_at is null', [$t['r'], $t['e'], $t['l']]);
            if (! $e || ! $l || ! $r) {
                return [403, 'La matrícula o la lección ya no están disponibles.'];
            }
            // Solo para firmar lo que se guarda (certificado, asistencia) a nombre de quien abrió el contenido: esta petición no tiene sesión.
            if ($user = User::query()->find($t['u'])) {
                auth()->setUser($user);
            }
            $why = $write ? $this->blocked($t, $e, $l, $r) : (RunLink::member((string) $t['u'], $p->company_id) ? null : ['closed', 'Ya no tienes acceso a esta empresa.']);
            $out = $why === null ? $fn(['e' => $e, 'l' => $l, 'r' => $r, 'actor' => RunLink::actor($e), 'registration' => RunLink::registration($e->id, $l->id, (int) $r->attempt_number), 'user' => (string) $t['u']] + $x) : [403, $why[1]];
            if ($write && $out[0] >= 400) {
                Runtime::reject($r->id, $why[0] ?? 'invalid');
            }

            return $out;
        });
    }

    /** @param array<string, mixed> $t @return ?array{0: string, 1: string} motivo (Runtime::REASONS) y mensaje */
    private function blocked(array $t, object $e, object $l, object $r): ?array
    {
        $idle = max(10, min(1440, (int) LegalParams::number('aul.scorm_commit_token_ttl_minutes', 120))) * 60;

        return match (true) {
            time() - max((int) $t['i'], strtotime((string) $r->last_commit_at) ?: 0) > $idle => ['expired', 'Pasó mucho tiempo desde el último guardado. Vuelve a abrir el contenido para continuar.'],
            ! RunLink::member((string) $t['u'], $e->company_id) => ['closed', 'Ya no tienes acceso a esta empresa.'],
            ! DB::selectOne("select 1 as ok from feature_flags where module_code = 'AUL' and mode = 'enabled' and deleted_at is null") => ['closed', 'El aula virtual no está activa.'],
            $e->status === 'cancelled' || ($e->access_until && strtotime($e->access_until) < time()) => ['closed', 'La matrícula está anulada o venció su acceso.'],
            (int) $r->attempt_number < (int) DB::selectOne('select max(attempt_number) as n from scorm_tracking where enrollment_id = ? and lesson_id = ? and deleted_at is null', [$e->id, $l->id])->n => ['replaced', 'Este intento ya se reemplazó por uno nuevo. Vuelve a abrir el contenido.'],
            default => ($locked = AulController::lockedReason($e, $l->id)) === null ? null : ['locked', $locked],
        };
    }

    private function json(int $code, mixed $data): Response
    {
        return $this->respond($code, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json');
    }

    private function text(int $code, string $text): Response
    {
        return $this->respond($code, $text, 'text/plain; charset=UTF-8');
    }

    private function respond(int $code, string $body, string $type): Response
    {
        // El tipo de un documento de pausa lo puso el paquete: nunca se muestra como página.
        $safe = preg_match('#^(application/json|text/plain)\b#i', $type) ? $type : 'application/octet-stream';
        $r = response($code === 204 ? '' : $body, $code, ['Content-Type' => $safe, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Experience-API-Version' => Xapi::VERSION,
            'X-Experience-API-Consistent-Through' => gmdate('Y-m-d\TH:i:s\Z'), 'Content-Security-Policy' => "default-src 'none'"]);
        if ($code === 200 && $body !== '') {
            $r->headers->set('ETag', '"'.sha1($body).'"');
        }
        $r->headers->remove('Set-Cookie');

        return $r;
    }
}
