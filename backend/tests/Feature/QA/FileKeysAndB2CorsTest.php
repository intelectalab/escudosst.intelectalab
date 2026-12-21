<?php

// docs/02 §10 y docs/09 §1: claves de archivo <company_id>/<module>/<entity>/<uuid>.<ext>, lectura retrocompatible de
// claves anteriores (company/<id>/AAAA/MM/<uuid>.ext) y política/comando CORS de Backblaze B2.

use App\Core\Auth\Permissions;
use App\Core\Support\B2Cors;
use App\Core\Support\FileKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
});

afterEach(function () {
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('construye claves de archivo estándar sin datos personales ni saltos de carpeta', function () {
    $cid = HUAYLAS_ID;
    $eid = (string) Str::uuid7();
    $fid = (string) Str::uuid7();

    expect(FileKey::forCompany($cid, 'doc', $eid, $fid, 'PDF'))->toBe("{$cid}/DOC/{$eid}/{$fid}.pdf")
        ->and(FileKey::forCompany($cid, null, null, $fid, 'jpg'))->toBe("{$cid}/GEN/general/{$fid}.jpg")
        ->and(FileKey::forCompany($cid, '../act', '../Juan Perez 12345678', $fid, '.png'))
        ->toBe("{$cid}/ACT/juanperez12345678/{$fid}.png");

    // Disco local compartido: lleva prefijo medical/ para separar copias médicas; en S3/B2 va la clave limpia.
    expect(FileKey::forMedical($cid, 'EMO', $eid, $fid, 'bin', 'local'))->toBe("medical/{$cid}/EMO/{$eid}/{$fid}.bin")
        ->and(FileKey::forMedical($cid, 'EMO', $eid, $fid, 'bin', 's3'))->toBe("{$cid}/EMO/{$eid}/{$fid}.bin");
});

it('guarda subidas nuevas con clave <company>/<module>/<entity>/<uuid>.<ext> y sigue leyendo claves anteriores', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $entityId = (string) Str::uuid7();
    $pdf = samplePdfForTests();

    // 1) POST /files con módulo y entidad
    $up = $this->post('/api/v1/files', [
        'file' => UploadedFile::fake()->createWithContent('politica.pdf', $pdf),
        'module' => 'POL',
        'entity_type' => 'sst_policies',
        'entity_id' => $entityId,
    ], $h)->assertCreated()->json('data.id');

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $key1 = DB::selectOne('select object_key from files where id = ?', [$up])->object_key;
    expect($key1)->toBe(HUAYLAS_ID."/POL/{$entityId}/{$up}.pdf");
    expect(Storage::disk('local')->exists($key1))->toBeTrue();

    // 2) Subida con URL firmada (/files/upload-urls + confirm) respetando module y entity_id
    $u = $this->postJson('/api/v1/files/upload-urls', [
        'name' => 'acta.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => strlen($pdf),
        'sha256' => hash('sha256', $pdf),
        'module' => 'COM',
        'entity_type' => 'committee_meetings',
        'entity_id' => $entityId,
    ], $h)->assertCreated()->json('data');
    $this->call('PUT', $u['upload_url'], [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();
    $f2 = $this->postJson("/api/v1/files/{$u['id']}/confirm", [], $h)->assertCreated()->json('data.id');

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $key2 = DB::selectOne('select object_key from files where id = ?', [$f2])->object_key;
    expect($key2)->toBe(HUAYLAS_ID."/COM/{$entityId}/{$f2}.pdf");

    // 3) Un archivo previo guardado con el formato antiguo (company/<id>/2026/12/<uuid>.pdf) se sigue descargando igual.
    $oldId = (string) Str::uuid7();
    $oldKey = 'company/'.HUAYLAS_ID."/2026/12/{$oldId}.pdf";
    Storage::disk('local')->put($oldKey, $pdf);
    DB::insert("insert into files (id, company_id, bucket, object_key, original_name, mime_type, size_bytes, sha256, module_code, status, exif_stripped, is_medical)
                values (?, ?, 'local', ?, 'antiguo.pdf', 'application/pdf', ?, decode(?, 'hex'), 'DOC', 'available', false, false)",
        [$oldId, HUAYLAS_ID, $oldKey, strlen($pdf), hash('sha256', $pdf)]);
    DB::select("select set_config('app.company_id', '', false)");

    expect($this->get("/api/v1/files/{$oldId}", $h)->assertOk()->streamedContent())->toBe($pdf);
});

it('genera reglas CORS válidas para Backblaze B2 y escudo:b2-cors --dry-run termina en 0', function () {
    $rules = B2Cors::rules(['https://sst.consultora.pe/ruta']);
    expect($rules)->toHaveCount(1)
        ->and($rules[0]['AllowedMethods'])->toContain('PUT', 'GET', 'HEAD')
        ->and($rules[0]['AllowedHeaders'])->toContain('Content-Type', 'x-amz-server-side-encryption')
        ->and($rules[0]['ExposeHeaders'])->toContain('ETag')
        ->and($rules[0]['AllowedOrigins'])->toContain('https://sst.consultora.pe');

    // El archivo versionado deploy/b2-cors.json (cuando el repo está montado) es JSON válido.
    $corsFile = dirname(base_path()).'/deploy/b2-cors.json';
    if (is_file($corsFile)) {
        $parsed = json_decode((string) file_get_contents($corsFile), true);
        expect($parsed)->toBeArray()->and($parsed['CORSRules'][0]['AllowedMethods'] ?? [])->toContain('PUT');
    }

    $exit = Artisan::call('escudo:b2-cors', ['--dry-run' => true, '--origin' => ['https://escudosst.com']]);
    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('escudosst-direct-upload')->toContain('https://escudosst.com');
});
