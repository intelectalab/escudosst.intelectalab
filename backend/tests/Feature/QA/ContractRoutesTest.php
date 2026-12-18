<?php

// docs/08 §9 y §12: re-autenticación en POST /auth/reauth con la cabecera X-Reauth-Token, y subida de archivos con URL
// firmada (POST /files/upload-urls → PUT → POST /files/{id}/confirm → GET /files/{id}/download-url).

use App\Core\Adapters\LaravelFileStorage;
use App\Core\Auth\Permissions;
use App\Core\Contracts\FileStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('medical')->beginTransaction();
});

/** El usuario de ESENCIAL como médico ocupacional en Huaylas, con VMD activo (como en VMD/IndicatorsTest). */
function ctDoctor(): array
{
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'VMD' and deleted_at is null", [HUAYLAS_ID]);
    $role = DB::selectOne("select id from roles where account_id is null and code = 'occupational_doctor'")->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    DB::select("select set_config('app.company_id', '', false)");

    return authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
}

afterEach(function () {
    DB::connection('medical')->rollBack();
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('el personal se re-autentica en /auth/reauth y la clave sirve en X-Reauth-Token y en X-Medical-Reauth', function () {
    $doc = ctDoctor();
    $this->postJson('/api/v1/vmd/programs', ['code' => 'VMD-CT0', 'name' => 'Sin clave', 'target_risk' => 'noise'], $doc)->assertStatus(401)->assertJsonPath('type', 'reauth_required');

    $r = medReauth('/api/v1/auth/reauth', $doc, ESENCIAL_EMAIL)->assertOk();
    expect($r->json('data.reauth_token'))->toBe($r->json('data.reauth_id'))->and($r->json('data.expires_at'))->not->toBeEmpty();
    $t = $r->json('data.reauth_token');

    $this->postJson('/api/v1/vmd/programs', ['code' => 'VMD-CT1', 'name' => 'Con X-Reauth-Token', 'target_risk' => 'noise'], $doc + ['X-Reauth-Token' => $t])->assertCreated();
    $this->postJson('/api/v1/vmd/programs', ['code' => 'VMD-CT2', 'name' => 'Con la cabecera anterior', 'target_risk' => 'noise'], $doc + ['X-Medical-Reauth' => $t])->assertCreated();

    // Contraseña equivocada: 422 y queda como acceso denegado.
    $this->postJson('/api/v1/auth/reauth', ['password' => 'no-es', 'code' => '000000', 'purpose' => 'Control'], $doc)->assertStatus(422);
});

it('sube un archivo con URL firmada, lo confirma con su huella y entrega una URL de descarga', function () {
    Storage::fake('local');
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $sha = hash('sha256', $pdf);

    $this->postJson('/api/v1/files/upload-urls', ['name' => 'virus.exe', 'mime_type' => 'application/x-msdownload', 'size_bytes' => 10], $h)
        ->assertStatus(422)->assertJsonValidationErrors('mime_type');
    $u = $this->postJson('/api/v1/files/upload-urls', ['name' => 'acta.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($pdf), 'sha256' => $sha, 'module' => 'DOC'], $h)
        ->assertCreated()->assertJsonPath('data.method', 'PUT')->json('data');
    expect($u['upload_url'])->toContain('signature=')->and($u['headers']['Content-Type'])->toBe('application/pdf');

    // Antes de subir: 409. La URL sin firma o con otro tamaño no sirve.
    $this->postJson("/api/v1/files/{$u['id']}/confirm", [], $h)->assertStatus(409);
    $this->call('PUT', preg_replace('/&?signature=[^&]+/', '', $u['upload_url']), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertStatus(403);
    $this->call('PUT', $u['upload_url'], [], [], [], ['CONTENT_TYPE' => 'application/pdf'], 'corto')->assertStatus(422);
    $this->call('PUT', $u['upload_url'], [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk()->assertJsonPath('data.received', strlen($pdf));

    $this->postJson("/api/v1/files/{$u['id']}/confirm", ['sha256' => str_repeat('0', 64)], $h)->assertStatus(422)->assertJsonValidationErrors('sha256');
    $f = $this->postJson("/api/v1/files/{$u['id']}/confirm", [], $h)->assertCreated()
        ->assertJsonPath('data.mime_type', 'application/pdf')->assertJsonPath('data.size_bytes', strlen($pdf))->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select encode(sha256, 'hex') as h from files where id = ?", [$f])->h)->toBe($sha);
    // La subida ya se usó: no se confirma dos veces.
    $this->postJson("/api/v1/files/{$u['id']}/confirm", [], $h)->assertNotFound();

    $d = $this->getJson("/api/v1/files/{$f}/download-url", $h)->assertOk()->json('data');
    expect($d['url'])->toContain('signature=');
    expect($this->get($d['url'])->assertOk()->streamedContent())->toBe($pdf);
});

it('con un almacenamiento que firma URLs (B2), la subida va directo al bucket y al confirmar se borra la copia de paso', function () {
    Storage::fake('local');
    $inner = new LaravelFileStorage;
    // Simula B2: firma la URL de subida; los bytes «subidos» se dejan en el disco de prueba, en la clave de paso.
    $b2 = new class($inner) implements FileStorage
    {
        public array $signed = [];

        public function __construct(private FileStorage $in) {}

        public function supportsSignedUrls(string $bucket): bool
        {
            return true;
        }

        public function temporaryUploadUrl(string $bucket, string $path, DateTimeInterface $expires, string $mime): ?array
        {
            $this->signed[] = $path;

            return ['url' => "https://b2.test/{$path}?X-Amz-Signature=abc", 'headers' => ['x-amz-server-side-encryption' => 'AES256']];
        }

        public function put(string $bucket, string $path, mixed $contents, array $options = []): bool
        {
            return $this->in->put($bucket, $path, $contents, $options);
        }

        public function get(string $bucket, string $path): ?string
        {
            return $this->in->get($bucket, $path);
        }

        public function exists(string $bucket, string $path): bool
        {
            return $this->in->exists($bucket, $path);
        }

        public function delete(string $bucket, string $path): bool
        {
            return $this->in->delete($bucket, $path);
        }

        public function readStream(string $bucket, string $path): mixed
        {
            return $this->in->readStream($bucket, $path);
        }

        public function writeStream(string $bucket, string $path, mixed $stream, array $options = []): bool
        {
            return $this->in->writeStream($bucket, $path, $stream, $options);
        }

        public function download(string $bucket, string $path, ?string $name = null, array $headers = []): StreamedResponse
        {
            return $this->in->download($bucket, $path, $name, $headers);
        }

        public function response(string $bucket, string $path, ?string $name = null, array $headers = [], string $disposition = 'inline'): StreamedResponse
        {
            return $this->in->response($bucket, $path, $name, $headers, $disposition);
        }

        public function localPath(string $bucket, string $path): ?string
        {
            return $this->in->localPath($bucket, $path);
        }
    };
    app()->instance(FileStorage::class, $b2);
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $pdf = "%PDF-1.4\n%%EOF\n";

    $u = $this->postJson('/api/v1/files/upload-urls', ['name' => 'plano.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($pdf)], $h)->assertCreated()->json('data');
    expect($u['upload_url'])->toStartWith('https://b2.test/staging/'.HUAYLAS_ID.'/')
        ->and($u['headers'])->toMatchArray(['Content-Type' => 'application/pdf', 'x-amz-server-side-encryption' => 'AES256']);
    $key = $b2->signed[0];

    $this->postJson("/api/v1/files/{$u['id']}/confirm", [], $h)->assertStatus(409);
    Storage::disk('local')->put($key, $pdf);   // el cliente sube a B2
    $this->postJson("/api/v1/files/{$u['id']}/confirm", [], $h)->assertCreated()->assertJsonPath('data.size_bytes', strlen($pdf));
    expect(Storage::disk('local')->exists($key))->toBeFalse();
});
