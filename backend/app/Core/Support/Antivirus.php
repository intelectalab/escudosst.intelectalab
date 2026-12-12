<?php

namespace App\Core\Support;

/**
 * Cliente de clamd (ClamAV) por TCP con el comando INSTREAM (docs/10 §6 «Subida de archivos: antivirus»).
 * El archivo se envía en trozos al contenedor «clamav»; clamd responde «stream: OK» o «stream: <virus> FOUND».
 */
final class Antivirus
{
    /** ¿Está configurado el servidor clamd? */
    public static function enabled(): bool
    {
        return trim((string) config('escudo.antivirus.host')) !== '';
    }

    /**
     * Revisa un archivo. Devuelve el nombre del virus encontrado o null si está limpio.
     *
     * @throws \RuntimeException si clamd no responde o responde algo que no se entiende
     */
    public static function scan(string $path): ?string
    {
        $host = (string) config('escudo.antivirus.host');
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
