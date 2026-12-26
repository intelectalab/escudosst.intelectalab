<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Support\SafeHttp;
use App\Modules\AUL\AulaPlatform;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Dominio aislado de los paquetes SCORM (DA-71, RN-AUL-46): el contenido de un paquete es de un tercero y se abre en otro dominio,
 * sin las cookies ni los datos del sistema. Ese dominio solo responde las rutas de los paquetes y esas rutas no responden en ningún
 * otro (middleware IsolateContentDomain). Vacío: los paquetes se guardan, pero no se abren.
 */
final class ContentDomain
{
    private const CACHE = 'aul:scorm-domain';

    private const CHECK = 'aul:scorm-domain-check';

    public static function host(): ?string
    {
        return Cache::remember(self::CACHE, 60, fn () => AulaPlatform::get('aul.scorm_content_domain') ?? '') ?: null;
    }

    public static function configured(): bool
    {
        return self::host() !== null;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE);
        Cache::forget(self::CHECK);
    }

    /** https://dominio; en local, un nombre .localhost usa http y el puerto de la API. */
    public static function origin(): ?string
    {
        $h = self::host();
        if ($h === null) {
            return null;
        }
        if (str_ends_with($h, '.localhost') && ! app()->environment('production')) {
            return 'http://'.$h.':'.(request()->getPort() ?: 8000);
        }

        return 'https://'.$h;
    }

    /** Dominios propios del sistema: nunca sirven para abrir paquetes. @return list<string> */
    public static function systemHosts(): array
    {
        $urls = [config('escudo.frontend_url'), config('app.url'), ...(array) config('cors.allowed_origins', [])];

        return array_values(array_unique(array_filter(array_map(fn ($u) => strtolower((string) parse_url((string) $u, PHP_URL_HOST)), $urls))));
    }

    /** Direcciones de la aplicación que pueden mostrar un paquete dentro de su página: la principal, las permitidas y las marcas verificadas. */
    public static function allowedAppOrigin(string $origin): ?string
    {
        $origin = rtrim(strtolower(trim($origin)), '/');
        $p = parse_url($origin);
        if (! is_array($p) || ! isset($p['scheme'], $p['host']) || array_diff_key($p, ['scheme' => 1, 'host' => 1, 'port' => 1])) {
            return null;
        }
        $known = array_map(fn ($u) => rtrim(strtolower((string) $u), '/'), [config('escudo.frontend_url'), ...(array) config('cors.allowed_origins', [])]);
        if (in_array($origin, $known, true)) {
            return $origin;
        }
        $brand = $p['scheme'] === 'https' && ! isset($p['port']) && DB::connection('platform')->selectOne(
            "select 1 as ok from white_label_settings where custom_domain = ? and domain_verified_at is not null and status = 'active' and deleted_at is null", [$p['host']]);

        return $brand ? $origin : null;
    }

    /** Texto con que el dominio demuestra que llega a este servidor. */
    public static function proof(string $host): string
    {
        return substr(hash_hmac('sha256', 'scorm-domain|'.$host, (string) config('app.key')), 0, 32);
    }

    /** Comprueba desde internet que el dominio llega a este servidor. @return array{ok: bool, message: string, at: string} */
    public static function check(): array
    {
        $h = self::host();
        if ($h === null) {
            return ['ok' => false, 'message' => 'Primero escribe y guarda el dominio.', 'at' => now()->toIso8601String()];
        }
        try {
            $r = SafeHttp::for("https://{$h}/api/v1/public/scorm/ping", 10)->get("https://{$h}/api/v1/public/scorm/ping");
            $ok = $r->successful() && hash_equals(self::proof($h), (string) $r->json('proof'));
            $msg = $ok ? 'El dominio responde y llega a este servidor: los paquetes ya se pueden abrir.'
                : 'El dominio responde, pero no llega a EscudoSST. Revisa que apunte a este servidor y que ya esté publicado.';
        } catch (RuntimeException $e) {
            [$ok, $msg] = [false, str_contains($e->getMessage(), 'No se encontró') ? 'El dominio todavía no apunta a ningún servidor. El cambio puede tardar unas horas desde que lo configuras.'
                : 'No se pudo conectar con el dominio: aún no está publicado en el servidor o le falta su certificado.'];
        } catch (Throwable) {
            [$ok, $msg] = [false, 'No se pudo conectar con el dominio.'];
        }
        $out = ['ok' => $ok, 'message' => $msg, 'at' => now()->toIso8601String()];
        Cache::forever(self::CHECK, $out);

        return $out;
    }

    /** @return ?array{ok: bool, message: string, at: string} */
    public static function lastCheck(): ?array
    {
        return self::configured() ? Cache::get(self::CHECK) : null;
    }
}
