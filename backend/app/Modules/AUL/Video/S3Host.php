<?php

namespace App\Modules\AUL\Video;

use App\Core\Support\SafeHttp;
use App\Core\Tenancy\CompanyContext;
use Aws\S3\S3Client;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Almacenamiento propio compatible con S3 (Amazon S3, Cloudflare R2, Backblaze B2, MinIO…). El video se ve tal como se subió: no se
 * convierte a otras calidades. El bucket debe permitir (CORS) las subidas desde la dirección del sistema.
 */
final class S3Host extends VideoHost
{
    public function test(): string
    {
        $status = $this->head('HeadBucket', []);
        if ($status !== 200) {
            throw new RuntimeException($status === 404 ? 'No existe ese bucket.' : 'El almacenamiento rechazó la clave o el bucket ('.$status.').');
        }

        return 'Conexión correcta con el bucket «'.$this->conn->storage_bucket.'».';
    }

    public function createUpload(string $title, int $bytes, string $mime): array
    {
        $ext = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'][$mime] ?? 'mp4';
        $key = 'aula/'.app(CompanyContext::class)->companyId.'/'.Str::uuid().'.'.$ext;

        return ['external_id' => $key, 'upload' => ['method' => 'put_whole', 'create' => false, 'url' => $this->presign('PutObject', ['Key' => $key, 'ContentType' => $mime], 3600 * 6),
            'headers' => ['Content-Type' => $mime], 'chunk' => 0]];
    }

    public function status(object $asset): array
    {
        $status = $this->head('HeadObject', ['Key' => $asset->external_id]);

        return match ($status) {
            200 => ['status' => 'ready'],
            404 => ['status' => 'uploading'],
            default => throw new RuntimeException('El almacenamiento no dejó revisar el video ('.$status.').'),
        };
    }

    public function playback(object $asset, int $expires): array
    {
        if ($this->conn->signed_playback_enabled) {
            return ['kind' => 'file', 'url' => $this->presign('GetObject', ['Key' => $asset->external_id], max(60, min($expires - time(), 604800)))];
        }

        return ['kind' => 'file', 'url' => 'https://'.$this->conn->playback_hostname.'/'.implode('/', array_map('rawurlencode', explode('/', $asset->external_id)))];
    }

    public function delete(object $asset): void
    {
        $url = $this->presign('DeleteObject', ['Key' => $asset->external_id], 300);
        $this->call(fn () => SafeHttp::for($url, 20)->delete($url));
    }

    public function download(object $asset, int $expires): ?string
    {
        $name = (Str::slug(mb_substr($asset->title, 0, 80)) ?: 'video').'.'.pathinfo($asset->external_id, PATHINFO_EXTENSION);

        return $this->presign('GetObject', ['Key' => $asset->external_id, 'ResponseContentDisposition' => 'attachment; filename="'.$name.'"'], max(60, min($expires - time(), 604800)));
    }

    private function head(string $command, array $args): int
    {
        $url = $this->presign($command, $args, 300);
        try {
            return SafeHttp::for($url, 15)->head($url)->status();
        } catch (ConnectionException) {
            throw new RuntimeException('No se pudo conectar con el almacenamiento.');
        }
    }

    private function presign(string $command, array $args, int $seconds): string
    {
        $s3 = new S3Client(['version' => 'latest', 'region' => $this->conn->storage_region ?: 'us-east-1', 'endpoint' => $this->conn->api_base_url, 'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required', 'credentials' => ['key' => $this->secrets['access_key'], 'secret' => $this->secrets['secret_key']]]);

        return (string) $s3->createPresignedRequest($s3->getCommand($command, ['Bucket' => $this->conn->storage_bucket] + $args), "+{$seconds} seconds")->getUri();
    }
}
