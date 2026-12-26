<?php

namespace App\Modules\AUL\Video;

use RuntimeException;

/** Mux: token de acceso (id y secreto) y llave de firma para la reproducción protegida. */
final class MuxHost extends VideoHost
{
    private const API = 'https://api.mux.com/video/v1';

    public function test(): string
    {
        $this->call(fn () => $this->api()->get(self::API.'/assets?limit=1'));
        if ($this->conn->signed_playback_enabled) {
            $this->jwt('prueba', time() + 60);   // avisa ahora si la llave de firma no se puede leer
        }

        return 'Conexión correcta con tu entorno de Mux.';
    }

    public function createUpload(string $title, int $bytes, string $mime): array
    {
        $r = $this->call(fn () => $this->api()->post(self::API.'/uploads', ['cors_origin' => rtrim((string) config('escudo.frontend_url'), '/'), 'timeout' => 86400,
            'new_asset_settings' => ['playback_policies' => [$this->conn->signed_playback_enabled ? 'signed' : 'public']]]))->json('data');

        // El id de la subida identifica el video hasta que Mux crea el suyo (ver status()).
        return ['external_id' => 'upload:'.$r['id'], 'upload' => ['method' => 'put', 'create' => false, 'url' => (string) $r['url'], 'headers' => [], 'chunk' => 32 * 1024 * 1024]];
    }

    public function status(object $asset): array
    {
        $id = $asset->external_id;
        $extra = [];
        if (str_starts_with($id, 'upload:')) {
            $u = $this->call(fn () => $this->api()->get(self::API.'/uploads/'.rawurlencode(substr($id, 7))))->json('data');
            if (in_array($u['status'] ?? '', ['errored', 'cancelled', 'timed_out'], true)) {
                return ['status' => 'error', 'error' => 'La subida a Mux no terminó: súbelo de nuevo.'];
            }
            if (empty($u['asset_id'])) {
                return ['status' => 'uploading'];
            }
            $id = (string) $u['asset_id'];
            $extra = ['external_id' => $id];
        }
        $v = $this->call(fn () => $this->api()->get(self::API.'/assets/'.rawurlencode($id)))->json('data');
        $track = array_values(array_filter($v['tracks'] ?? [], fn ($t) => ($t['type'] ?? '') === 'video'))[0] ?? [];

        return $extra + ['status' => match ($v['status'] ?? '') {
            'ready' => 'ready', 'errored' => 'error', default => 'processing',
        }, 'error' => 'Mux no pudo procesar el video: '.mb_substr((string) ($v['errors']['messages'][0] ?? 'súbelo de nuevo.'), 0, 200), 'duration' => (float) ($v['duration'] ?? 0) > 0 ? (int) ceil((float) $v['duration']) : null,
            'width' => $track['max_width'] ?? null, 'height' => $track['max_height'] ?? null, 'playback_id' => $v['playback_ids'][0]['id'] ?? null];
    }

    public function playback(object $asset, int $expires): array
    {
        $url = 'https://stream.mux.com/'.rawurlencode((string) $asset->playback_id).'.m3u8';

        return ['kind' => 'hls', 'url' => $this->conn->signed_playback_enabled ? $url.'?token='.$this->jwt((string) $asset->playback_id, $expires) : $url];
    }

    public function delete(object $asset): void
    {
        if (! str_starts_with($asset->external_id, 'upload:')) {
            $this->call(fn () => $this->api()->delete(self::API.'/assets/'.rawurlencode($asset->external_id)));
        }
    }

    private function jwt(string $sub, int $expires): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $kid = $this->secrets['signing_key_id'];
        $raw = $this->secrets['signing_private_key'];
        $pem = str_contains($raw, '-----BEGIN') ? $raw : (string) base64_decode($raw, true);
        $key = openssl_pkey_get_private($pem);
        $body = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid])).'.'.$b64((string) json_encode(['sub' => $sub, 'aud' => 'v', 'exp' => $expires, 'kid' => $kid]));
        if (! $key || ! openssl_sign($body, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('La llave de firma de Mux no se puede leer: pégala completa, tal como la entrega Mux.');
        }

        return $body.'.'.$b64($sig);
    }

    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http()->withBasicAuth($this->secrets['token_id'], $this->secrets['token_secret']);
    }
}
