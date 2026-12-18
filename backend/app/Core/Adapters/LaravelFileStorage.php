<?php

namespace App\Core\Adapters;

use App\Core\Contracts\FileStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * FileStorage sobre los discos de Laravel (config/filesystems.php): local en desarrollo y S3/B2 en producción.
 * Cada «bucket» es un disco: local, s3, medical, backups.
 */
final class LaravelFileStorage implements FileStorage
{
    public function put(string $bucket, string $path, mixed $contents, array $options = []): bool
    {
        return (bool) $this->disk($bucket)->put($path, $contents, $options);
    }

    public function get(string $bucket, string $path): ?string
    {
        return $this->disk($bucket)->get($path);
    }

    public function exists(string $bucket, string $path): bool
    {
        return $this->disk($bucket)->exists($path);
    }

    public function delete(string $bucket, string $path): bool
    {
        return $this->disk($bucket)->delete($path);
    }

    public function readStream(string $bucket, string $path): mixed
    {
        return $this->disk($bucket)->readStream($path);
    }

    public function writeStream(string $bucket, string $path, mixed $stream, array $options = []): bool
    {
        return (bool) $this->disk($bucket)->writeStream($path, $stream, $options);
    }

    public function download(string $bucket, string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        return $this->adapter($bucket)->download($path, $name, $headers);
    }

    public function response(string $bucket, string $path, ?string $name = null, array $headers = [], string $disposition = 'inline'): StreamedResponse
    {
        return $this->adapter($bucket)->response($path, $name, $headers, $disposition);
    }

    public function localPath(string $bucket, string $path): ?string
    {
        return $this->supportsSignedUrls($bucket) ? null : $this->adapter($bucket)->path($path);
    }

    public function temporaryUploadUrl(string $bucket, string $path, \DateTimeInterface $expires, string $mime): ?array
    {
        if (! $this->supportsSignedUrls($bucket)) {
            return null;
        }
        $r = $this->adapter($bucket)->temporaryUploadUrl($path, $expires, ['ContentType' => $mime]);

        return ['url' => (string) $r['url'], 'headers' => array_map(fn ($v) => is_array($v) ? implode(', ', $v) : (string) $v, $r['headers'] ?? [])];
    }

    public function supportsSignedUrls(string $bucket): bool
    {
        return $this->adapter($bucket) instanceof AwsS3V3Adapter;
    }

    private function disk(string $bucket): Filesystem
    {
        return Storage::disk($bucket);
    }

    private function adapter(string $bucket): FilesystemAdapter
    {
        /** @var FilesystemAdapter $d */
        $d = Storage::disk($bucket);

        return $d;
    }
}
