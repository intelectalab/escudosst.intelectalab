<?php

namespace App\Core\Adapters;

use App\Core\Contracts\PdfRenderer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PdfRenderer con el servicio «pdf» (Gotenberg: Chromium aislado, en la red interna y sin salida a internet; docs/01 §1.4 y
 * docs/15 §2.2). El HTML va completo (estilos y fuentes dentro, sin recursos remotos) a /forms/chromium/convert/html.
 * Si el servicio no responde, el documento igual sale con el motor interno (DompdfRenderer) y queda en el registro.
 */
final class GotenbergPdfRenderer implements PdfRenderer
{
    public function __construct(private string $url, private int $timeout = 60, private ?PdfRenderer $fallback = null) {}

    public function render(string $html, array $options = []): string
    {
        $landscape = ($options['orientation'] ?? 'portrait') === 'landscape';
        [$w, $h] = ($options['paper'] ?? 'A4') === 'letter' ? [8.5, 11] : [8.27, 11.69];
        try {
            $r = Http::timeout($this->timeout)->attach('files', $html, 'index.html', ['Content-Type' => 'text/html'])
                ->post(rtrim($this->url, '/').'/forms/chromium/convert/html', [
                    'paperWidth' => (string) $w, 'paperHeight' => (string) $h, 'landscape' => $landscape ? 'true' : 'false',
                    // Los márgenes los pone cada plantilla con @page.
                    'marginTop' => '0', 'marginBottom' => '0', 'marginLeft' => '0', 'marginRight' => '0',
                    'preferCssPageSize' => 'false', 'printBackground' => 'true', 'skipNetworkIdleEvent' => 'true',
                ]);
            if ($r->successful() && str_starts_with($r->body(), '%PDF')) {
                return $r->body();
            }
            throw new \RuntimeException('respuesta '.$r->status());
        } catch (Throwable $e) {
            if (! $this->fallback) {
                throw new \RuntimeException('El servicio de PDF no respondió: '.$e->getMessage(), 0, $e);
            }
            Log::warning('Servicio de PDF sin respuesta; se usa el motor interno', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return $this->fallback->render($html, $options);
        }
    }

    public function name(): string
    {
        return 'gotenberg';
    }

    /** ¿Responde el servicio? (Salud del sistema). */
    public function healthy(): bool
    {
        try {
            return Http::timeout(5)->get(rtrim($this->url, '/').'/health')->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
