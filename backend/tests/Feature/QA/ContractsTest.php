<?php

use App\Core\Adapters\DompdfRenderer;
use App\Core\Adapters\FakeMailChannel;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * docs/01 §2.1: interfaces intercambiables. Cada módulo pide la interfaz; la implementación se cambia en un solo lugar
 * (App\Providers\ContractsServiceProvider).
 */

it('cada interfaz tiene su implementación', function () {
    expect(app(FileStorage::class))->toBeInstanceOf(LaravelFileStorage::class)
        ->and(app(MailChannel::class))->toBeInstanceOf(LaravelMailChannel::class)
        ->and(app(MessagingChannel::class))->toBeInstanceOf(WhatsAppCloud::class)
        ->and(app(SignatureProvider::class))->toBeInstanceOf(SimpleSignatureProvider::class)
        ->and(app(MedicalRepository::class))->toBeInstanceOf(MedicalConnection::class)
        ->and(app(MedicalRepository::class)->db()->getName())->toBe('medical')
        ->and(app(PdfRenderer::class))->toBeInstanceOf(DompdfRenderer::class);

    config(['escudo.pdf.driver' => 'gotenberg']);
    app()->forgetInstance(PdfRenderer::class);
    expect(app(PdfRenderer::class))->toBeInstanceOf(GotenbergPdfRenderer::class);
});

it('el correo se cambia de canal sin tocar los módulos: con el de prueba queda guardado y no sale', function () {
    $fake = new FakeMailChannel;
    app()->instance(MailChannel::class, $fake);

    $this->postJson('/api/v1/auth/password/forgot', ['email' => ESENCIAL_EMAIL])->assertStatus(202);

    expect($fake->sent)->toHaveCount(1)
        ->and($fake->sent[0]['to'])->toBe(ESENCIAL_EMAIL);
});

it('los archivos pasan por FileStorage (local: sin URL firmada del proveedor)', function () {
    Storage::fake('local');
    $files = app(FileStorage::class);

    expect($files->put('local', 'pruebas/a.txt', 'hola'))->toBeTrue()
        ->and($files->exists('local', 'pruebas/a.txt'))->toBeTrue()
        ->and($files->get('local', 'pruebas/a.txt'))->toBe('hola')
        ->and($files->localPath('local', 'pruebas/a.txt'))->toEndWith('a.txt')
        ->and($files->supportsSignedUrls('local'))->toBeFalse()
        ->and($files->temporaryUploadUrl('local', 'pruebas/b.txt', now()->addMinutes(5), 'text/plain'))->toBeNull()
        ->and($files->download('local', 'pruebas/a.txt', 'a.txt')->headers->get('content-disposition'))->toContain('a.txt')
        ->and($files->delete('local', 'pruebas/a.txt'))->toBeTrue()
        ->and($files->exists('local', 'pruebas/a.txt'))->toBeFalse();
});

it('el PDF sale del servicio aislado y, si no responde, del motor interno', function () {
    Http::fake([
        'pdf.test/forms/chromium/convert/html' => Http::sequence()->push('%PDF-1.7 servicio', 200)->push('caído', 503),
    ]);
    $r = new GotenbergPdfRenderer('http://pdf.test', 5, new DompdfRenderer);

    expect($r->render('<html><body>Hola</body></html>', ['orientation' => 'landscape']))->toBe('%PDF-1.7 servicio');
    Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/forms/chromium/convert/html')
        && collect($q->data())->contains(fn ($f) => ($f['name'] ?? null) === 'landscape' && $f['contents'] === 'true')
        && collect($q->data())->contains(fn ($f) => ($f['name'] ?? null) === 'files' && ($f['filename'] ?? null) === 'index.html'));

    expect(substr($r->render('<html><body>Hola</body></html>'), 0, 4))->toBe('%PDF');   // respaldo: Dompdf
    expect(fn () => (new GotenbergPdfRenderer('http://pdf.test', 5))->render('<p>x</p>'))->toThrow(RuntimeException::class);
});

it('WhatsApp y firma responden por su interfaz', function () {
    $wa = app(MessagingChannel::class, ['provider' => ['live' => false, 'provider' => 'meta', 'settings' => ['template_alert' => 'alerta_sst']]]);
    expect($wa->ready())->toBeFalse()
        ->and($wa->template('alert'))->toBe('alerta_sst')
        ->and($wa->language())->toBe('es')
        ->and(app(SignatureProvider::class)->name())->toBe('simple');
});
