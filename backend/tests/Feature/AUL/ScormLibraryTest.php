<?php

// Biblioteca de paquetes SCORM (ESC-AUL-28, RN-AUL-45 y 46): validación del manifiesto, repetidos y versiones, y curso que no se publica.

use App\Core\Auth\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID) + ['Accept' => 'application/json'];
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function scormZip(array $files): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'scorm').'.zip';
    $z = new ZipArchive;
    $z->open($path, ZipArchive::CREATE);
    foreach ($files as $name => $body) {
        $z->addFromString($name, $body);
    }
    $z->close();

    return new UploadedFile($path, 'curso.zip', 'application/zip', null, true);
}

function scormManifest(string $version = '1.2', string $href = 'index.html', string $extra = ''): string
{
    return '<?xml version="1.0"?><manifest identifier="ARNES" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">'
        ."<metadata><schema>ADL SCORM</schema><schemaversion>{$version}</schemaversion></metadata>"
        .'<organizations default="O"><organization identifier="O"><title>Uso del arnés</title><item identifier="I" identifierref="R"><title>Uno</title>'.$extra.'</item></organization></organizations>'
        .'<resources><resource identifier="R" type="webcontent" adlcp:scormtype="sco"'.($href !== '' ? " href=\"{$href}\"" : '').'/></resources></manifest>';
}

function scormUpload(object $t, UploadedFile $f, array $data = [])
{
    return $t->post('/api/v1/aul/admin/scorm', ['file' => $f] + $data, $t->h);
}

it('lee el manifiesto de SCORM 1.2 y 2004 y deja el paquete listo', function () {
    $r = scormUpload($this, scormZip(['imsmanifest.xml' => scormManifest('1.2', 'index.html?x=1', '<adlcp:masteryscore>80</adlcp:masteryscore><adlcp:maxtimeallowed>0000:30:00</adlcp:maxtimeallowed>'), 'index.html' => 'a']))->assertCreated();
    expect($r->json('data.status'))->toBe('ready');
    $p = collect($this->getJson('/api/v1/aul/admin/scorm', $this->h)->assertOk()->json('data'))->firstWhere('id', $r->json('data.id'));
    expect($p['title'])->toBe('Uso del arnés')->and($p['standard'])->toBe('scorm_12')->and((float) $p['mastery_score'])->toBe(80.0)->and($p['max_time_allowed_seconds'])->toBe(1800)->and($p['entry_href'])->toBe('index.html?x=1');
    $r = scormUpload($this, scormZip(['imsmanifest.xml' => scormManifest('2004 4th Edition'), 'index.html' => 'b']), ['title' => 'Arnés 2004'])->assertCreated();
    $p = collect($this->getJson('/api/v1/aul/admin/scorm', $this->h)->json('data'))->firstWhere('id', $r->json('data.id'));
    expect($p['standard'])->toBe('scorm_2004')->and($p['scorm_edition'])->toBe('4th');
});

it('un paquete sin recurso de lanzamiento queda en error y no se usa en una lección', function () {
    foreach (['' => 'no indica el recurso', 'falta.html' => 'no está en el paquete', '../../etc/passwd' => 'fuera del paquete', 'https://otro.pe/x.html' => 'fuera del paquete'] as $href => $why) {
        $r = scormUpload($this, scormZip(['imsmanifest.xml' => scormManifest('2004 3rd Edition', $href)]))->assertCreated();
        expect($r->json('data.status'))->toBe('error')->and($r->json('data.errors.0'))->toContain($why);
    }
    $c = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Con paquete', 'hours' => 1, 'category' => 'Alto riesgo'], $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/lessons", ['lesson_type' => 'scorm', 'title' => 'P', 'scorm_package_id' => $r->json('data.id')], $this->h)->assertStatus(422);
});

it('rechaza lo que no es un paquete SCORM', function () {
    scormUpload($this, UploadedFile::fake()->createWithContent('x.zip', 'no soy un zip'))->assertStatus(422);
    scormUpload($this, scormZip(['index.html' => 'a']))->assertStatus(422)->assertJsonPath('detail', 'Falta el manifiesto (imsmanifest.xml, cmi5.xml, tincan.xml o los archivos de AICC): el .zip no es un paquete que el aula pueda abrir.');
    scormUpload($this, scormZip(['curso/imsmanifest.xml' => scormManifest()]))->assertStatus(422);
    scormUpload($this, scormZip(['imsmanifest.xml' => scormManifest(), '../fuera.html' => 'a']))->assertStatus(422);
    scormUpload($this, scormZip(['imsmanifest.xml' => '<!DOCTYPE m [<!ENTITY x SYSTEM "file:///etc/passwd">]><manifest>&x;</manifest>']))->assertStatus(422);
    scormUpload($this, scormZip(['imsmanifest.xml' => scormManifest('AICC')]))->assertStatus(422);
});

it('avisa el paquete repetido, versiona y archiva el anterior; el curso con paquete no se publica', function () {
    $body = ['imsmanifest.xml' => scormManifest(), 'index.html' => uniqid()];
    $v1 = scormUpload($this, $z = scormZip($body))->assertCreated()->json('data.id');
    copy($z->getRealPath(), $again = $z->getRealPath().'2.zip');
    scormUpload($this, new UploadedFile($again, 'curso.zip', 'application/zip', null, true))->assertStatus(409)->assertJsonPath('existing.id', $v1);

    $c = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Con paquete', 'hours' => 1, 'category' => 'Alto riesgo'], $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/lessons", ['lesson_type' => 'scorm', 'title' => 'El arnés', 'scorm_package_id' => $v1], $this->h)->assertCreated();
    expect($this->postJson("/api/v1/aul/admin/courses/{$c}/publish", ['publish' => true], $this->h)->assertStatus(422)->json('detail'))->toContain('configurado el dominio');
    $this->deleteJson("/api/v1/aul/admin/scorm/{$v1}", [], $this->h)->assertStatus(409);

    $v2 = scormUpload($this, scormZip(['index.html' => 'nuevo'] + $body), ['replaces_package_id' => $v1])->assertCreated()->json('data.id');
    $all = fn () => collect($this->getJson('/api/v1/aul/admin/scorm', $this->h)->json('data'))->keyBy('id');
    expect($all()[$v2]['package_version'])->toBe(2)->and($all()[$v1]['status'])->toBe('ready');   // aún lo usa el curso
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update course_lessons set deleted_at = now() where course_id = ?', [$c]);
    App\Modules\AUL\Scorm\PackageLibrary::archiveReplaced(DB::connection());
    expect($all()[$v1]['status'])->toBe('archived');
    $this->deleteJson("/api/v1/aul/admin/scorm/{$v2}", [], $this->h)->assertOk();
});
