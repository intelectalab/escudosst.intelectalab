<?php

namespace App\Modules\AUL\Video;

use RuntimeException;

/** Bunny Stream: biblioteca (library_id), clave de la API y clave de protección del reproductor. */
final class BunnyHost extends VideoHost
{
    private const API = 'https://video.bunnycdn.com';

    public function test(): string
    {
        $this->call(fn () => $this->api()->get($this->url('?page=1&itemsPerPage=1')));

        return 'Conexión correcta con tu biblioteca de Bunny Stream.';
    }

    public function createUpload(string $title, int $bytes, string $mime): array
    {
        $id = (string) $this->call(fn () => $this->api()->post($this->url(), ['title' => $title]))->json('guid');
        $expires = time() + 86400;

        return ['external_id' => $id, 'upload' => ['method' => 'tus', 'create' => true, 'url' => self::API.'/tusupload', 'chunk' => 50 * 1024 * 1024,
            'metadata' => 'filetype '.base64_encode($mime).',title '.base64_encode($title),
            'headers' => ['AuthorizationSignature' => hash('sha256', $this->conn->library_id.$this->secrets['api_key'].$expires.$id), 'AuthorizationExpire' => (string) $expires,
                'VideoId' => $id, 'LibraryId' => (string) $this->conn->library_id]]];
    }

    public function status(object $asset): array
    {
        $v = $this->call(fn () => $this->api()->get($this->url('/'.rawurlencode($asset->external_id))))->json();

        return ['status' => match ((int) ($v['status'] ?? 0)) {
            0 => 'uploading', 4, 8 => 'ready', 5, 6 => 'error', default => 'processing',
        }, 'error' => 'Bunny no pudo procesar el video: súbelo de nuevo.', 'duration' => (int) ($v['length'] ?? 0) ?: null, 'width' => (int) ($v['width'] ?? 0) ?: null,
            'height' => (int) ($v['height'] ?? 0) ?: null, 'size' => (int) ($v['storageSize'] ?? 0) ?: null];
    }

    public function playback(object $asset, int $expires): array
    {
        $url = 'https://player.mediadelivery.net/embed/'.rawurlencode((string) $this->conn->library_id).'/'.rawurlencode($asset->external_id);
        if ($this->conn->signed_playback_enabled) {
            $url .= '?token='.hash('sha256', $this->secrets['token_key'].$asset->external_id.$expires).'&expires='.$expires;
        }

        return ['kind' => 'playerjs', 'url' => $url];
    }

    public function delete(object $asset): void
    {
        $this->call(fn () => $this->api()->delete($this->url('/'.rawurlencode($asset->external_id))));
    }

    /** Vuelve a procesar desde el archivo original; Bunny solo puede si la biblioteca guarda los originales. */
    public function retry(object $asset): bool
    {
        $gone = false;
        try {
            $this->call(function () use ($asset, &$gone) {
                $r = $this->api()->post($this->url('/'.rawurlencode($asset->external_id)).'/reencode');
                $gone = $r->status() === 400;

                return $r;
            });
        } catch (RuntimeException $e) {
            throw $gone ? new RuntimeException('Bunny ya no tiene el archivo original.') : $e;
        }

        return true;
    }

    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http()->withHeaders(['AccessKey' => $this->secrets['api_key']]);
    }

    private function url(string $tail = ''): string
    {
        return self::API.'/library/'.rawurlencode((string) $this->conn->library_id).'/videos'.$tail;
    }
}
