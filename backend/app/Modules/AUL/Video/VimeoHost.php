<?php

namespace App\Modules\AUL\Video;

use App\Modules\AUL\Scorm\ContentDomain;
use RuntimeException;

/**
 * Vimeo: token de acceso con los permisos private, upload y edit. Vimeo no firma la reproducción: la protección es que el video no
 * se ve en vimeo.com y solo se incrusta en los dominios autorizados.
 */
final class VimeoHost extends VideoHost
{
    private const API = 'https://api.vimeo.com';

    public function test(): string
    {
        $name = $this->call(fn () => $this->api()->get(self::API.'/me?fields=name'))->json('name');

        return 'Conexión correcta con la cuenta de Vimeo'.(is_string($name) && $name !== '' ? " «{$name}»" : '').'.';
    }

    public function createUpload(string $title, int $bytes, string $mime): array
    {
        $r = $this->call(fn () => $this->api()->post(self::API.'/me/videos?fields=uri,upload', ['upload' => ['approach' => 'tus', 'size' => $bytes], 'name' => $title,
            'privacy' => ['view' => 'disable', 'embed' => 'whitelist', 'download' => false]]));
        $link = (string) $r->json('upload.upload_link');
        if (! preg_match('~/videos/(\d+)~', (string) $r->json('uri'), $m) || ! str_starts_with($link, 'https://')) {
            throw new RuntimeException('Vimeo no devolvió la dirección para subir el video.');
        }
        foreach ($this->domains() as $d) {
            $this->call(fn () => $this->api()->put(self::API."/videos/{$m[1]}/privacy/domains/".rawurlencode($d)));
        }

        return ['external_id' => $m[1], 'upload' => ['method' => 'tus', 'create' => false, 'url' => $link, 'headers' => [], 'chunk' => 50 * 1024 * 1024]];
    }

    public function status(object $asset): array
    {
        $v = $this->call(fn () => $this->api()->get(self::API.'/videos/'.rawurlencode($asset->external_id).'?fields=duration,width,height,player_embed_url,upload.status,transcode.status'))->json();
        parse_str((string) parse_url((string) ($v['player_embed_url'] ?? ''), PHP_URL_QUERY), $q);
        $up = $v['upload']['status'] ?? null;
        $tr = $v['transcode']['status'] ?? null;

        return ['status' => match (true) {
            $up === 'error' || $tr === 'error' => 'error', $tr === 'complete' => 'ready', $up === 'in_progress' => 'uploading', default => 'processing',
        }, 'error' => 'Vimeo no pudo procesar el video: súbelo de nuevo.', 'duration' => (int) ($v['duration'] ?? 0) ?: null, 'width' => (int) ($v['width'] ?? 0) ?: null,
            'height' => (int) ($v['height'] ?? 0) ?: null, 'playback_id' => is_string($q['h'] ?? null) ? $q['h'] : null];
    }

    public function playback(object $asset, int $expires): array
    {
        return ['kind' => 'vimeo', 'url' => 'https://player.vimeo.com/video/'.rawurlencode($asset->external_id).'?dnt=1&api=1'.($asset->playback_id ? '&h='.rawurlencode($asset->playback_id) : '')];
    }

    public function delete(object $asset): void
    {
        $this->call(fn () => $this->api()->delete(self::API.'/videos/'.rawurlencode($asset->external_id)));
    }

    /** Solo las cuentas de pago de Vimeo entregan los archivos; las demás responden sin enlaces. */
    public function download(object $asset, int $expires): ?string
    {
        $files = array_filter((array) $this->call(fn () => $this->api()->get(self::API.'/videos/'.rawurlencode($asset->external_id).'?fields=download'))->json('download'),
            fn ($f) => is_array($f) && is_string($f['link'] ?? null) && str_starts_with($f['link'], 'https://'));
        if (! $files) {
            throw new RuntimeException('Tu cuenta de Vimeo no entrega los archivos para descargar: depende del plan contratado con Vimeo.');
        }
        usort($files, fn ($a, $b) => (int) ($b['height'] ?? 0) <=> (int) ($a['height'] ?? 0));
        $fit = array_values(array_filter($files, fn ($f) => (int) ($f['height'] ?? 0) <= 1080));

        return ($fit ?: $files)[0]['link'];
    }

    /** @return list<string> dominios donde se puede incrustar: el del sistema y los que agregó la empresa */
    private function domains(): array
    {
        $app = parse_url((string) config('escudo.frontend_url'), PHP_URL_HOST);

        return array_values(array_unique(array_filter([$app ?: (ContentDomain::systemHosts()[0] ?? null), ...array_map('trim', explode(',', (string) $this->conn->allowed_domains))])));
    }

    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http(30)->withToken($this->secrets['access_token'])->withHeaders(['Accept' => 'application/vnd.vimeo.*+json; version=3.4']);
    }
}
