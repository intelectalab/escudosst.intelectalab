<?php

namespace App\Core\Contracts;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Almacenamiento de archivos (docs/01 §2.1 y docs/09 §1). «bucket» es el destino lógico guardado en files.bucket:
 * local (o s3 en producción con B2), medical (bucket médico aparte) y backups. Cambiar de proveedor (B2, S3, R2, MinIO) es
 * cambiar esta implementación o su configuración, sin tocar los módulos.
 */
interface FileStorage
{
    /** @param  string|resource  $contents */
    public function put(string $bucket, string $path, mixed $contents, array $options = []): bool;

    public function get(string $bucket, string $path): ?string;

    public function exists(string $bucket, string $path): bool;

    public function delete(string $bucket, string $path): bool;

    /** @return resource|null */
    public function readStream(string $bucket, string $path): mixed;

    /** @param  resource  $stream */
    public function writeStream(string $bucket, string $path, mixed $stream, array $options = []): bool;

    public function download(string $bucket, string $path, ?string $name = null, array $headers = []): StreamedResponse;

    public function response(string $bucket, string $path, ?string $name = null, array $headers = [], string $disposition = 'inline'): StreamedResponse;

    /** Ruta en el disco (solo destinos locales; null en almacenamiento remoto). */
    public function localPath(string $bucket, string $path): ?string;

    /**
     * URL firmada para SUBIR directo al almacenamiento (docs/08 §12 «/files/upload-urls»): solo con almacenamiento S3/B2.
     * Null cuando el destino es local: entonces la subida pasa por la API con un enlace firmado propio.
     *
     * @return array{url: string, headers: array<string, string>}|null
     */
    public function temporaryUploadUrl(string $bucket, string $path, \DateTimeInterface $expires, string $mime): ?array;

    /** ¿Admite URL firmadas del proveedor (S3/B2)? */
    public function supportsSignedUrls(string $bucket): bool;
}
