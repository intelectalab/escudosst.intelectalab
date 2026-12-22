<?php

namespace App\Core\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cliente de clamd (ClamAV) por TCP con el comando INSTREAM (docs/10 §6 «Subida de archivos: antivirus»).
 * El archivo se envía en trozos al contenedor «clamav»; clamd responde «stream: OK» o «stream: <virus> FOUND».
 */
final class Antivirus
{
    /** Marca de «ya respondió desde que se encendió»: desde ahí, si deja de responder, las subidas se detienen. */
    private const READY = 'antivirus:ready';

    /**
     * ¿Se revisan las subidas? Con CLAMAV_HOST en el servidor, siempre. Encendido desde el panel (Proveedores y claves ›
     * Antivirus), en cuanto clamd responde por primera vez: mientras el servidor lo levanta y carga las firmas, las
     * subidas siguen como antes; después, si deja de responder, se rechazan (no se guarda nada sin revisar).
     */
    public static function enabled(): bool
    {
        if (trim((string) config('escudo.antivirus.host')) !== '') {
            return true;
        }
        if (! self::wanted()) {
            Cache::forget(self::READY);

            return false;
        }
        if (Cache::get(self::READY)) {
            return true;
        }
        // Encendiéndose: se pregunta como mucho cada 30 segundos.
        $up = Cache::remember('antivirus:ping', 30, fn () => self::ping() ? 1 : 0);
        if ($up) {
            Cache::forever(self::READY, now()->toIso8601String());
        }

        return (bool) $up;
    }

    /** ¿El Dueño lo encendió en el panel? (cacheado 60 s: se consulta en cada subida) */
    public static function wanted(): bool
    {
        return (bool) Cache::remember('antivirus:wanted', 60, fn () => rescue(fn () => Providers::live('antivirus'), false, false) ? 1 : 0);
    }

    public static function host(): string
    {
        return trim((string) config('escudo.antivirus.host')) ?: 'clamav';
    }

    /** PING → PONG: clamd está arriba y con sus firmas cargadas. */
    public static function ping(): bool
    {
        return self::command('zPING') === 'PONG';
    }

    /** Versión de las firmas, p. ej. «ClamAV 1.4.1/27490/Sun Dec 21 09:21:02 2026» (null si no responde). */
    public static function version(): ?string
    {
        return self::command('zVERSION');
    }

    private static function command(string $cmd): ?string
    {
        $sock = @stream_socket_client('tcp://'.self::host().':'.(int) config('escudo.antivirus.port', 3310), $errno, $errstr, 3);
        if (! $sock) {
            return null;
        }
        stream_set_timeout($sock, 5);
        fwrite($sock, $cmd."\0");
        $reply = trim((string) stream_get_contents($sock), "\0\r\n ");
        fclose($sock);

        return $reply !== '' ? $reply : null;
    }

    /**
     * Revisa un archivo. Devuelve el nombre del virus encontrado o null si está limpio.
     *
     * @throws \RuntimeException si clamd no responde o responde algo que no se entiende
     */
    public static function scan(string $path): ?string
    {
        $host = self::host();
        $port = (int) config('escudo.antivirus.port', 3310);
        $timeout = max(5, (int) config('escudo.antivirus.timeout', 30));
        $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $timeout);
        if (! $sock) {
            throw new \RuntimeException("clamd no responde ({$errstr})");
        }
        stream_set_timeout($sock, $timeout);
        $in = fopen($path, 'rb');
        if (! $in) {
            fclose($sock);
            throw new \RuntimeException('No se pudo leer el archivo');
        }
        try {
            fwrite($sock, "zINSTREAM\0");
            while (! feof($in)) {
                $chunk = (string) fread($in, 65536);
                if ($chunk === '') {
                    break;
                }
                fwrite($sock, pack('N', strlen($chunk)).$chunk);
            }
            fwrite($sock, pack('N', 0));
            $reply = trim((string) stream_get_contents($sock), "\0\r\n ");
        } finally {
            fclose($in);
            fclose($sock);
        }
        if (str_ends_with($reply, 'OK')) {
            return null;
        }
        if (preg_match('/:\s*(.+)\s+FOUND$/', $reply, $m)) {
            return $m[1];
        }
        throw new \RuntimeException('Respuesta de clamd no reconocida: '.mb_substr($reply, 0, 120));
    }
}
