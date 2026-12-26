<?php

namespace App\Modules\AUL\Scorm;

/** Permisos firmados y de vida corta de los paquetes SCORM (RN-AUL-47). No dicen quién es la persona ni sirven para nada más. */
final class RunToken
{
    /** Lo que dura abierto el contenido de un paquete: una jornada con holgura. El guardado del avance usa el suyo, más corto. */
    public const CONTENT_SECONDS = 43200;

    /** @param array<string, mixed> $data */
    public static function make(string $kind, array $data, int $seconds): string
    {
        $body = self::b64((string) json_encode($data + ['x' => time() + $seconds]));

        return $body.'.'.self::sign($kind, $body);
    }

    /** @return ?array<string, mixed> null si está alterado o venció; con $expired también lo devuelve vencido (para contarlo) */
    public static function read(string $kind, string $token, bool $expired = false): ?array
    {
        [$body, $sig] = explode('.', $token, 2) + [1 => ''];
        if ($body === '' || ! hash_equals(self::sign($kind, $body), $sig)) {
            return null;
        }
        $d = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);

        return is_array($d) && ($expired || (int) ($d['x'] ?? 0) > time()) ? $d : null;
    }

    private static function sign(string $kind, string $body): string
    {
        return self::b64(hash_hmac('sha256', "scorm|{$kind}|{$body}", (string) config('app.key'), true));
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
