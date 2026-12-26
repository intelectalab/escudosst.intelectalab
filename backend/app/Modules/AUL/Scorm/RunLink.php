<?php

namespace App\Modules\AUL\Scorm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Cómo se abre una parte según su estándar. SCORM habla con el marco de la página; cmi5, xAPI y AICC envían su avance por internet, así que
 * reciben una dirección del mismo dominio aislado con un permiso firmado que solo sirve para esa matrícula, lección e intento (RN-AUL-47).
 */
final class RunLink
{
    /** Quien estudia, sin su nombre, documento ni correo: el mismo código en todos los cursos de la empresa (RN-AUL-52). */
    public static function actor(object $e): string
    {
        $who = $e->worker_id ?? $e->contractor_worker_id ?? $e->external_learner_id ?? $e->user_id ?? $e->id;

        return 'p-'.substr(hash_hmac('sha256', "xapi|{$e->company_id}|{$who}", (string) config('app.key')), 0, 24);
    }

    /** @return array{objectType: string, account: array{homePage: string, name: string}} */
    public static function agent(string $name): array
    {
        return ['objectType' => 'Agent', 'account' => ['homePage' => rtrim((string) config('escudo.frontend_url'), '/'), 'name' => $name]];
    }

    /** La misma en todas las partes de un intento. */
    public static function registration(string $enrollment, string $lesson, int $attempt): string
    {
        return Uuid::uuid5($enrollment, "{$lesson}|{$attempt}")->toString();
    }

    /** Actividad de la parte: en cmi5 la fija el aula; en xAPI manda la del manifiesto. */
    public static function activity(object $p, array $part): string
    {
        return $p->standard === 'cmi5' ? rtrim((string) config('escudo.frontend_url'), '/').'/xapi/'.$p->id.'/'.md5((string) ($part['activity'] ?? $part['id'])) : (string) ($part['activity'] ?? $part['id']);
    }

    /**
     * Dirección con que se abre la parte. $contentUrl es la del marco (…/{permiso}/_run.html).
     *
     * @param  ?object  $e  matrícula; null si es una prueba del personal, que no guarda nada
     */
    public static function href(object $p, array $part, string $contentUrl, ?object $e = null, ?object $l = null, ?object $row = null, string $user = '', ?string $session = null): string
    {
        if (! in_array($p->standard, ['cmi5', 'xapi', 'aicc'], true)) {
            return $part['href'];
        }
        $session ??= (string) Str::uuid();
        $data = ['c' => $p->company_id, 'p' => $p->id, 'q' => $part['id'], 's' => $session, 'i' => time()] + ($e ? ['e' => $e->id, 'l' => $l->id, 'r' => $row->id, 'u' => $user] : []);
        $run = RunToken::make('remote', $data, RunToken::CONTENT_SECONDS);
        $base = substr($contentUrl, 0, -strlen('_run.html'));
        if ($p->standard === 'aicc') {
            return self::add($part['href'], ['aicc_sid' => $session, 'aicc_url' => "{$base}_aicc/{$run}"]);
        }
        $q = ['endpoint' => "{$base}_xapi/{$run}/", 'actor' => json_encode(self::agent($e ? self::actor($e) : 'p-prueba'), JSON_UNESCAPED_SLASHES),
            'registration' => $e ? self::registration($e->id, $l->id, (int) $row->attempt_number) : self::registration($p->id, 'prueba', 1)];

        return self::add($part['href'], $p->standard === 'cmi5' ? $q + ['fetch' => "{$base}_xapi/{$run}/fetch", 'activityId' => self::activity($p, $part)]
            // El permiso va en la dirección: esta credencial está porque el estándar la pide y no abre nada.
            : $q + ['auth' => 'Basic '.base64_encode('aula:'.$session), 'activity_id' => self::activity($p, $part)]);
    }

    /** @return array<string, mixed> la parte del paquete con sus datos de lanzamiento */
    public static function part(object $p, string $id): array
    {
        return array_values(array_filter(Runtime::scos($p), fn ($s) => $s['id'] === $id))[0] ?? ['id' => $id, 'title' => $p->title, 'href' => $p->entry_href];
    }

    /** @param array<string, string> $q */
    private static function add(string $href, array $q): string
    {
        [$path, $hash] = explode('#', $href, 2) + [1 => null];

        return $path.(str_contains($path, '?') ? '&' : '?').http_build_query($q, '', '&', PHP_QUERY_RFC3986).($hash === null ? '' : '#'.$hash);
    }

    /** ¿La persona sigue teniendo acceso a la empresa? */
    public static function member(string $user, string $company): bool
    {
        return (bool) DB::selectOne("select 1 as ok from memberships where user_id = ? and company_id = ? and status = 'active' and deleted_at is null and (expires_at is null or expires_at > now())", [$user, $company]);
    }
}
