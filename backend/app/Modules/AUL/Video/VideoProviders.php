<?php

namespace App\Modules\AUL\Video;

use App\Core\Support\FieldCipher;
use RuntimeException;

/** Proveedores de video que una empresa puede conectar (DA-69) y qué datos pide cada uno. */
final class VideoProviders
{
    public const NAMES = ['vimeo' => 'Vimeo', 'bunny_stream' => 'Bunny Stream', 'cloudflare_stream' => 'Cloudflare Stream', 'mux' => 'Mux', 's3_compatible' => 'Almacenamiento propio (compatible con S3)'];

    /** Los que entregan un archivo para bajar. Bunny y Mux piden configurarlo antes en su panel: por ahora no se ofrece. */
    public const DOWNLOADS = ['vimeo', 'cloudflare_stream', 's3_compatible'];

    private const HOSTS = ['vimeo' => VimeoHost::class, 'bunny_stream' => BunnyHost::class, 'cloudflare_stream' => CloudflareHost::class, 'mux' => MuxHost::class, 's3_compatible' => S3Host::class];

    /**
     * fields: columnas de media_connections; secrets: claves cifradas. [etiqueta, ayuda, obligatorio: true | false | 'signed' (solo con reproducción protegida) | 'unsigned' (solo sin ella)].
     */
    public const FORM = [
        'vimeo' => ['signed' => false, 'fields' => ['allowed_domains' => ['Otros dominios donde se verá', 'El dominio del sistema ya se incluye. Separa varios con coma.', false]],
            'secrets' => ['access_token' => ['Token de acceso', 'Se crea en developer.vimeo.com, con los permisos «private», «upload» y «edit».', true]],
            'note' => 'Los videos no aparecen en vimeo.com y solo se ven en los dominios autorizados. Esta privacidad pide un plan de pago de Vimeo.'],
        'bunny_stream' => ['signed' => true, 'fields' => ['library_id' => ['Id de la biblioteca', 'Número de la biblioteca de video en el panel de Bunny.', true]],
            'secrets' => ['api_key' => ['Clave de la API de la biblioteca', 'En Bunny: Stream › tu biblioteca › API.', true],
                'token_key' => ['Clave de protección del reproductor', 'En Bunny: tu biblioteca › Security › Token authentication key. Activa ahí la protección por token.', 'signed']], 'note' => null],
        'cloudflare_stream' => ['signed' => true, 'fields' => ['library_id' => ['Id de la cuenta', 'En el panel de Cloudflare, 32 letras y números.', true],
            'playback_hostname' => ['Dominio de reproducción', 'Por ejemplo: customer-abc123.cloudflarestream.com', true]],
            'secrets' => ['api_token' => ['Token de la API', 'Con permiso de edición de Stream.', true]], 'note' => null],
        'mux' => ['signed' => true, 'fields' => [], 'secrets' => ['token_id' => ['Id del token de acceso', 'En Mux: Settings › Access Tokens, con permiso de Mux Video.', true], 'token_secret' => ['Secreto del token de acceso', 'Mux lo muestra una sola vez.', true],
            'signing_key_id' => ['Id de la llave de firma', 'En Mux: Settings › Signing Keys.', 'signed'], 'signing_private_key' => ['Llave privada de firma', 'Pégala completa, tal como la entrega Mux.', 'signed']], 'note' => null],
        's3_compatible' => ['signed' => true, 'fields' => ['api_base_url' => ['Dirección del servicio', 'Empieza con https://. La da tu proveedor (endpoint).', true], 'storage_bucket' => ['Bucket', null, true], 'storage_region' => ['Región', 'Vacío: us-east-1.', false],
            'playback_hostname' => ['Dominio público del bucket', 'Se usa solo si apagas la reproducción protegida.', 'unsigned']],
            'secrets' => ['access_key' => ['Id de la clave', null, true], 'secret_key' => ['Clave secreta', null, true]],
            'note' => 'El video se ve tal como se sube: conviene MP4 (H.264). El bucket debe permitir (CORS) el método PUT desde la dirección del sistema.'],
    ];

    /** @return array<string, string> */
    public static function secrets(object $conn): array
    {
        $raw = $conn->credentials_enc ? json_decode((string) FieldCipher::decrypt($conn->credentials_enc), true) : null;

        return is_array($raw) ? $raw : [];
    }

    /** @return list<string> datos obligatorios que faltan */
    public static function missing(string $provider, array $fields, array $secrets, bool $signed): array
    {
        $out = [];
        foreach (['fields' => $fields, 'secrets' => $secrets] as $group => $values) {
            foreach (self::FORM[$provider][$group] as $k => [, , $required]) {
                if (($required === true || ($required === 'signed' && $signed) || ($required === 'unsigned' && ! $signed)) && trim((string) ($values[$k] ?? '')) === '') {
                    $out[] = $k;
                }
            }
        }

        return $out;
    }

    public static function host(object $conn): VideoHost
    {
        $class = self::HOSTS[$conn->provider] ?? throw new RuntimeException('Ese proveedor de video no está disponible.');
        $secrets = self::secrets($conn);
        if (self::missing($conn->provider, (array) $conn, $secrets, (bool) $conn->signed_playback_enabled)) {
            throw new RuntimeException('A la conexión de video le faltan datos: complétala en Aula virtual › Videos.');
        }

        return new $class($conn, $secrets);
    }
}
