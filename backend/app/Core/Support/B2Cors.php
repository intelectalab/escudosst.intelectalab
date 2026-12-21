<?php

namespace App\Core\Support;

use Aws\S3\S3Client;
use RuntimeException;

/**
 * Configura las reglas CORS de un bucket S3/Backblaze B2 para permitir la subida directa desde el navegador con
 * URL firmada (POST /api/v1/files/upload-urls, docs/09 §1).
 */
final class B2Cors
{
    /**
     * Construye las reglas CORS para el origen configurado (FRONTEND_URL / APP_URL) más orígenes adicionales opcionales.
     *
     * @param  list<string>  $extraOrigins
     * @return list<array<string, mixed>>
     */
    public static function rules(array $extraOrigins = []): array
    {
        $origins = [];
        foreach ([config('app.frontend_url'), env('FRONTEND_URL'), config('app.url'), ...$extraOrigins] as $raw) {
            $o = self::normalizeOrigin((string) $raw);
            if ($o !== null && ! in_array($o, $origins, true)) {
                $origins[] = $o;
            }
        }
        if ($origins === []) {
            $origins = ['https://escudosst.com'];
        }

        return [[
            'ID' => 'escudosst-direct-upload',
            'AllowedOrigins' => $origins,
            'AllowedMethods' => ['PUT', 'GET', 'HEAD'],
            'AllowedHeaders' => [
                'Content-Type',
                'Content-Length',
                'Content-MD5',
                'x-amz-server-side-encryption',
                'x-amz-content-sha256',
                'x-amz-date',
                'x-amz-security-token',
            ],
            'ExposeHeaders' => ['ETag', 'x-amz-request-id'],
            'MaxAgeSeconds' => 3600,
        ]];
    }

    /**
     * Aplica las reglas CORS al bucket configurado en config/filesystems.php (disco «s3» o «medical»).
     *
     * @param  list<string>  $extraOrigins
     * @return array{bucket: string, endpoint: ?string, rules: list<array<string, mixed>>}
     */
    public static function apply(string $diskName, array $extraOrigins = [], bool $dryRun = false): array
    {
        $cfg = (array) config("filesystems.disks.{$diskName}", []);
        $rules = self::rules($extraOrigins);
        if (($cfg['driver'] ?? null) !== 's3' || empty($cfg['bucket'])) {
            if ($dryRun) {
                return ['bucket' => (string) ($cfg['bucket'] ?? '(sin configurar)'), 'endpoint' => $cfg['endpoint'] ?? null, 'rules' => $rules];
            }
            throw new RuntimeException("El disco «{$diskName}» no está configurado con driver s3/B2 y bucket en deploy/backend.env.");
        }
        if (! $dryRun) {
            $client = new S3Client(array_filter([
                'version' => 'latest',
                'region' => $cfg['region'] ?: 'us-east-1',
                'endpoint' => $cfg['endpoint'] ?: null,
                'use_path_style_endpoint' => (bool) ($cfg['use_path_style_endpoint'] ?? true),
                'credentials' => [
                    'key' => (string) ($cfg['key'] ?? ''),
                    'secret' => (string) ($cfg['secret'] ?? ''),
                ],
            ], fn ($v) => $v !== null));
            $client->putBucketCors([
                'Bucket' => (string) $cfg['bucket'],
                'CORSConfiguration' => ['CORSRules' => $rules],
            ]);
        }

        return ['bucket' => (string) $cfg['bucket'], 'endpoint' => $cfg['endpoint'] ?? null, 'rules' => $rules];
    }

    private static function normalizeOrigin(string $url): ?string
    {
        $u = trim($url);
        if ($u === '') {
            return null;
        }
        $p = parse_url($u);
        if (! is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = isset($p['port']) ? ':'.$p['port'] : '';

        return "{$scheme}://".strtolower($p['host']).$port;
    }
}
