<?php

namespace App\Core\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Llamadas a direcciones que escribe un usuario (Nubefact de la empresa, webhooks, Moodle, CRM): solo https hacia
 * internet. Se rechaza una dirección que apunte a la red interna (Docker, el servidor, 169.254.169.254, IP privadas o
 * reservadas, IPv4 e IPv6), no se siguen redirecciones (una respuesta 302 podría llevar a la red interna) y la conexión
 * se fija a la IP ya revisada (así un DNS que cambia entre la revisión y la llamada no la desvía).
 */
final class SafeHttp
{
    /** Cliente listo para $url: lanza RuntimeException con un mensaje para el usuario si la dirección no es segura. */
    public static function for(string $url, int $timeout = 30): PendingRequest
    {
        [$host, $port, $ip] = self::check($url);
        $options = ['allow_redirects' => false];
        if ($ip !== null) {
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]];
        }

        return Http::timeout($timeout)->withOptions($options);
    }

    /** @return array{0: string, 1: int, 2: ?string} host, puerto e IP pública a la que se conecta (null si el host no resuelve y la configuración lo permite). */
    public static function check(string $url): array
    {
        $p = parse_url(trim($url));
        if (! is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host'])) {
            throw new RuntimeException('La dirección debe empezar con https://');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new RuntimeException('La dirección no puede llevar usuario ni contraseña.');
        }
        $host = strtolower(trim($p['host'], '[]'));
        $port = (int) ($p['port'] ?? 443);
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || ! str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('La dirección apunta a la red interna del servidor.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            if (config('escudo.safe_http_allow_unresolved', false)) {
                return [$host, $port, null];
            }
            throw new RuntimeException('No se encontró la dirección '.$host.'.');
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new RuntimeException('La dirección apunta a la red interna del servidor.');
            }
        }

        return [$host, $port, $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        // IPv4 dentro de IPv6 (::ffff:127.0.0.1) se revisa como IPv4.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! preg_match('/^(100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|0\.|fc|fd|fe[89ab])/i', $ip);   // CGNAT, «esta red», IPv6 local
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        $ips = array_values(array_filter($ips));

        return $ips ?: (@gethostbynamel($host) ?: []);
    }
}
