<?php

namespace App\Modules\AUL\Video;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/** Cloudflare Stream: id de la cuenta (library_id), dominio customer-….cloudflarestream.com y token de la API con permiso de Stream. */
final class CloudflareHost extends VideoHost
{
    public function test(): string
    {
        $this->call(fn () => $this->api()->get($this->url()));

        return 'Conexión correcta con tu cuenta de Cloudflare Stream.';
    }

    public function createUpload(string $title, int $bytes, string $mime): array
    {
        $meta = ['name '.base64_encode($title), 'maxDurationSeconds '.base64_encode('21600'), 'expiry '.base64_encode(gmdate('Y-m-d\TH:i:s\Z', time() + 86400))];
        if ($this->conn->signed_playback_enabled) {
            $meta[] = 'requiresignedurls';
        }
        $r = $this->call(fn () => $this->api()->withHeaders(['Tus-Resumable' => '1.0.0', 'Upload-Length' => (string) $bytes, 'Upload-Metadata' => implode(',', $meta)])->post($this->url().'?direct_user=true'));
        $id = $r->header('stream-media-id');
        $location = $r->header('Location');
        if ($id === '' || ! str_starts_with($location, 'https://')) {
            throw new RuntimeException('Cloudflare no devolvió la dirección para subir el video.');
        }

        // Cloudflare pide trozos de 5 a 200 MB, múltiplos de 256 KB.
        return ['external_id' => $id, 'upload' => ['method' => 'tus', 'create' => false, 'url' => $location, 'headers' => [], 'chunk' => 52428800]];
    }

    public function status(object $asset): array
    {
        $v = (array) $this->call(fn () => $this->api()->get($this->url('/'.rawurlencode($asset->external_id))))->json('result');
        $state = (string) ($v['status']['state'] ?? '');

        return ['status' => match (true) {
            $state === 'error' => 'error', $state === 'pendingupload' => 'uploading', (bool) ($v['readyToStream'] ?? false) && $state === 'ready' => 'ready', default => 'processing',
        }, 'error' => 'Cloudflare no pudo procesar el video: '.mb_substr((string) (($v['status']['errorReasonText'] ?? '') ?: 'súbelo de nuevo.'), 0, 200),
            'duration' => (float) ($v['duration'] ?? 0) > 0 ? (int) ceil((float) $v['duration']) : null, 'width' => (int) ($v['input']['width'] ?? 0) > 0 ? (int) $v['input']['width'] : null,
            'height' => (int) ($v['input']['height'] ?? 0) > 0 ? (int) $v['input']['height'] : null, 'size' => (int) ($v['size'] ?? 0) ?: null];
    }

    public function playback(object $asset, int $expires): array
    {
        $id = $asset->external_id;
        if ($this->conn->signed_playback_enabled) {
            $expires = min($expires, time() + 86000);   // Cloudflare admite hasta 24 horas
            $left = $expires - time();
            // Un mismo permiso sirve a varias personas un rato: Cloudflare limita cuántos se piden al día.
            $id = Cache::remember("aul:cf-token:{$asset->id}", max(30, intdiv(min($left, 1200), 4)), fn () => (string) $this->call(
                fn () => $this->api()->post($this->url('/'.rawurlencode($asset->external_id)).'/token', ['exp' => $expires]))->json('result.token'));
        }

        return ['kind' => 'hls', 'url' => 'https://'.$this->conn->playback_hostname.'/'.rawurlencode($id).'/manifest/video.m3u8'];
    }

    public function delete(object $asset): void
    {
        $this->call(fn () => $this->api()->delete($this->url('/'.rawurlencode($asset->external_id))));
    }

    public function download(object $asset, int $expires): ?string
    {
        // El archivo MP4 se genera la primera vez que alguien lo pide; mientras tanto, Cloudflare dice cuánto le falta.
        $path = $this->url('/'.rawurlencode($asset->external_id));
        $d = $this->call(fn () => $this->api()->get($path.'/downloads'))->json('result.default');
        if (! is_array($d) || $d === []) {
            $d = $this->call(fn () => $this->api()->post($path.'/downloads'))->json('result.default');
        }
        if (! is_array($d) || ($d['status'] ?? '') !== 'ready') {
            if (($d['status'] ?? '') === 'error') {
                throw new RuntimeException('Cloudflare no pudo preparar la descarga.');
            }

            return null;
        }
        $id = $asset->external_id;
        if ($this->conn->signed_playback_enabled) {
            $id = (string) $this->call(fn () => $this->api()->post($path.'/token', ['exp' => min($expires, time() + 86000), 'downloadable' => true]))->json('result.token');
        }

        return 'https://'.$this->conn->playback_hostname.'/'.rawurlencode($id).'/downloads/default.mp4?filename='.(substr(Str::slug($asset->title), 0, 100) ?: 'video');
    }

    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http()->withToken($this->secrets['api_token']);
    }

    private function url(string $tail = ''): string
    {
        return 'https://api.cloudflare.com/client/v4/accounts/'.rawurlencode((string) $this->conn->library_id).'/stream'.$tail;
    }
}
