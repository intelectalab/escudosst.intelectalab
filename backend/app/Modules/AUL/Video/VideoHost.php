<?php

namespace App\Modules\AUL\Video;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cuenta de video de una empresa en su proveedor (M-AUL DA-69): subir directo desde el navegador, consultar el procesamiento, dar el
 * permiso de reproducción y borrar. El archivo nunca pasa por EscudoSST y las claves nunca llegan al navegador.
 * Los errores salen como RuntimeException con un mensaje para la persona.
 */
abstract class VideoHost
{
    /** @param object $conn fila de media_connections @param array<string, string> $secrets claves descifradas */
    final public function __construct(protected object $conn, protected array $secrets) {}

    /** Comprueba las claves con una consulta que no cambia nada. Devuelve el mensaje de éxito. */
    abstract public function test(): string;

    /**
     * Prepara la subida directa.
     *
     * @return array{external_id: string, upload: array{method: string, url: string, headers: array<string, string>, create: bool, metadata?: string, chunk: int}}
     */
    abstract public function createUpload(string $title, int $bytes, string $mime): array;

    /** @return array{status: string, error?: ?string, duration?: ?int, width?: ?int, height?: ?int, size?: ?int, playback_id?: ?string} status: uploading | processing | ready | error */
    abstract public function status(object $asset): array;

    /** @return array{kind: string, url: string} kind: vimeo | playerjs (marco del proveedor) | hls | file (reproductor propio) */
    abstract public function playback(object $asset, int $expires): array;

    abstract public function delete(object $asset): void;

    /** Enlace temporal para bajar el video (proveedores de VideoProviders::DOWNLOADS); null si el proveedor todavía lo está preparando. */
    public function download(object $asset, int $expires): ?string
    {
        throw new RuntimeException('Este proveedor de video no permite descargarlo desde el aula.');
    }

    /** Pide volver a procesar un video que falló. false: el proveedor no tiene esa opción y solo queda volver a consultarlo. */
    public function retry(object $asset): bool
    {
        return false;
    }

    protected function http(int $timeout = 20): PendingRequest
    {
        return Http::timeout($timeout)->withOptions(['allow_redirects' => false])->acceptJson();
    }

    /** @param callable(): Response $call */
    protected function call(callable $call): Response
    {
        try {
            $r = $call();
        } catch (ConnectionException) {
            throw new RuntimeException('No se pudo conectar con el proveedor de video. Inténtalo en unos minutos.');
        }
        if ($r->successful()) {
            return $r;
        }
        throw new RuntimeException(match (true) {
            in_array($r->status(), [401, 403], true) => 'El proveedor rechazó la clave o le faltan permisos. Revisa los datos de la conexión.',
            $r->status() === 404 => 'El proveedor no encuentra ese video o esa cuenta.',
            $r->status() === 429 => 'El proveedor recibió demasiadas consultas. Inténtalo en unos minutos.',
            default => 'El proveedor de video respondió con un error ('.$r->status().').',
        });
    }
}
