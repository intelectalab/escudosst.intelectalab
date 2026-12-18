<?php

namespace App\Providers;

use App\Core\Adapters\DompdfRenderer;
use App\Core\Adapters\GotenbergPdfRenderer;
use App\Core\Adapters\LaravelFileStorage;
use App\Core\Adapters\LaravelMailChannel;
use App\Core\Adapters\MedicalConnection;
use App\Core\Contracts\FileStorage;
use App\Core\Contracts\MailChannel;
use App\Core\Contracts\MedicalRepository;
use App\Core\Contracts\MessagingChannel;
use App\Core\Contracts\PdfRenderer;
use App\Core\Contracts\SignatureProvider;
use App\Modules\FIR\SimpleSignatureProvider;
use App\Modules\NOT\WhatsAppCloud;
use Illuminate\Support\ServiceProvider;

/**
 * Implementación de cada interfaz intercambiable (docs/01 §2.1). Cambiar de proveedor es cambiar la clase aquí (o su
 * configuración), sin tocar los módulos que la usan.
 *
 *  FileStorage       → discos de Laravel (local / B2 por S3)          MailChannel → correo de Laravel (Elastic Email SMTP)
 *  MessagingChannel  → API Cloud de Meta (WhatsApp)                   SignatureProvider → firma simple con evidencias
 *  PdfRenderer       → Gotenberg (servicio «pdf» aislado) o Dompdf    MedicalRepository → conexión «medical»
 */
final class ContractsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FileStorage::class, LaravelFileStorage::class);
        $this->app->singleton(MailChannel::class, LaravelMailChannel::class);
        $this->app->singleton(MedicalRepository::class, MedicalConnection::class);
        $this->app->singleton(SignatureProvider::class, SimpleSignatureProvider::class);
        // Sin parámetros: con lo guardado en Panel › Proveedores y claves › WhatsApp; con ['provider' => …]: con esos datos
        // (prueba de conexión del panel y verificación del webhook).
        $this->app->bind(MessagingChannel::class, fn ($app, array $p = []) => new WhatsAppCloud($p['provider'] ?? null));
        $this->app->singleton(DompdfRenderer::class);
        $this->app->singleton(PdfRenderer::class, fn ($app) => match ((string) config('escudo.pdf.driver')) {
            'gotenberg' => new GotenbergPdfRenderer((string) config('escudo.pdf.url'), (int) config('escudo.pdf.timeout'), $app->make(DompdfRenderer::class)),
            default => $app->make(DompdfRenderer::class),
        });
    }
}
