<?php

// Abrir un paquete SCORM en su dominio (RN-AUL-46 a 50): aislamiento, permisos firmados, retomar, guardar, completar, rechazos y reinicio.

use App\Core\Auth\Permissions;
use App\Modules\AUL\AulaPlatform;
use App\Modules\AUL\Scorm\ContentController;
use App\Modules\AUL\Scorm\ContentDomain;
use App\Modules\AUL\Scorm\Runtime;
use App\Modules\AUL\Scorm\RunToken;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

const RUN_HOST = 'contenido-prueba.example.org';

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Event::listen(RequestHandled::class, fn () => app('auth')->forgetGuards());
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $this->owner = $db->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    $this->domain = AulaPlatform::get('aul.scorm_content_domain');
    AulaPlatform::set('aul.scorm_content_domain', RUN_HOST, $this->owner);
    ContentDomain::forget();
    Permissions::flush();
    $this->app_origin = rtrim((string) config('escudo.frontend_url'), '/');
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID) + ['Accept' => 'application/json'];
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    AulaPlatform::set('aul.scorm_content_domain', $this->domain ?? AulaPlatform::UNSET, $this->owner);
    ContentDomain::forget();
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function runZip(string $version = '1.2', int $parts = 1, string $extra = ''): UploadedFile
{
    $items = $res = '';
    for ($i = 1; $i <= $parts; $i++) {
        $items .= "<item identifier=\"I{$i}\" identifierref=\"R{$i}\"".($i === 1 ? ' parameters="?modo=1"' : '')."><title>Parte {$i}</title>{$extra}</item>";
        $res .= "<resource identifier=\"R{$i}\" type=\"webcontent\" adlcp:scormtype=\"sco\" href=\"p{$i}.html\"/>";
    }
    $path = tempnam(sys_get_temp_dir(), 'run').'.zip';
    $z = new ZipArchive;
    $z->open($path, ZipArchive::CREATE);
    $z->addFromString('imsmanifest.xml', '<?xml version="1.0"?><manifest identifier="M" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">'
        ."<metadata><schemaversion>{$version}</schemaversion></metadata><organizations default=\"O\"><organization identifier=\"O\"><title>Arnés</title>{$items}</organization></organizations><resources>{$res}</resources></manifest>");
    for ($i = 1; $i <= $parts; $i++) {
        $z->addFromString("p{$i}.html", '<p>'.uniqid().'</p>');
    }
    $z->addFromString('img/Foto.PNG', 'png');
    $z->addFromString('viejo.html', mb_convert_encoding('<p>Señal</p>', 'windows-1252', 'UTF-8'));
    $z->close();

    return new UploadedFile($path, 'curso.zip', 'application/zip', null, true);
}

/** Curso publicado con el paquete y un trabajador matriculado. @return array{0: string, 1: string, 2: array<string, string>} matrícula, lección y cabeceras */
function runCourse(object $t, UploadedFile $zip, string $source = 'package'): array
{
    $t->pkg = $t->post('/api/v1/aul/admin/scorm', ['file' => $zip], $t->h)->assertCreated()->json('data.id');
    $t->course = $t->postJson('/api/v1/aul/admin/courses', ['title' => 'Con paquete '.uniqid(), 'hours' => 1, 'category' => 'Alto riesgo'], $t->h)->assertCreated()->json('data.id');
    $t->postJson("/api/v1/aul/admin/courses/{$t->course}/lessons", ['lesson_type' => 'scorm', 'title' => 'El arnés', 'scorm_package_id' => $t->pkg, 'scorm_completion_source' => $source], $t->h)->assertCreated();
    $t->postJson("/api/v1/aul/admin/courses/{$t->course}/publish", ['publish' => true], $t->h)->assertOk();
    $wid = $t->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(40000000, 79999999), 'first_name' => 'Rosa', 'paternal_last_name' => 'Secreta'], $t->h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, worker_id, status, accepted_at) select ?, ?, id, ?, 'active', now() from roles where account_id is null and code = 'worker'", [HUAYLAS_ID, $uid, $wid]);
    DB::update('update workers set user_id = ? where id = ?', [$uid, $wid]);
    $e = DB::selectOne("insert into course_enrollments (company_id, course_id, worker_id, source, status, enrolled_at) values (?, ?, ?, 'manual', 'enrolled', now()) returning id", [HUAYLAS_ID, $t->course, $wid])->id;
    $l = DB::selectOne('select id from course_lessons where course_id = ?', [$t->course])->id;
    Permissions::flush();

    return [$e, $l, authHeaders(tokenFor(PROFESIONAL_EMAIL), HUAYLAS_ID)];
}

function runLaunch(object $t, string $e, string $l, array $h, array $data = [])
{
    return $t->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/scorm/launch", $data + ['origin' => $t->app_origin], $h);
}

function runCommit(object $t, string $e, string $l, array $h, string $token, array $cmi, bool $finish = false)
{
    return $t->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/scorm/commit", ['run_token' => $token, 'cmi' => $cmi, 'finish' => $finish], $h);
}

it('el contenido solo responde en su dominio, con permiso vigente, y ese dominio no responde nada más', function () {
    [$e, $l, $w] = runCourse($this, runZip());
    $d = runLaunch($this, $e, $l, $w)->assertOk()->json('data');
    expect($d['url'])->toStartWith('https://'.RUN_HOST.'/api/v1/public/scorm/')->and($d['href'])->toBe('p1.html?modo=1')
        ->and(json_encode($d))->not->toContain('Rosa')->not->toContain('Secreta');
    $base = substr($d['url'], 0, -strlen('_run.html'));
    $run = $this->get($d['url'])->assertOk();
    $csp = $run->headers->get('Content-Security-Policy');
    expect($run->getContent())->toContain('API_1484_11')->toContain('"'.$this->app_origin.'"')->not->toContain('__APP_ORIGIN__')
        ->and($csp)->toContain("connect-src 'self'")->toContain("frame-ancestors 'self' {$this->app_origin}")->and($run->headers->get('Set-Cookie'))->toBeNull();
    expect($this->get($base.'p1.html')->assertOk()->headers->get('Content-Type'))->toBe('text/html; charset=UTF-8')
        ->and($this->get($base.'viejo.html')->assertOk()->headers->get('Content-Type'))->toBe('text/html; charset=windows-1252');
    $this->get($base.'img/foto.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get($base.'p1.html', ['Range' => 'bytes=0-2'])->assertStatus(206);
    foreach (['nada.html', '../../.env', '%2e%2e/%2e%2e/.env', 'img/'] as $bad) {
        expect($this->get($base.$bad)->getStatusCode())->toBeIn([403, 404]);
    }
    $this->get(str_replace('/_run', 'x/_run', $d['url']))->assertStatus(403);   // firma alterada
    $old = RunToken::make('content', ['c' => HUAYLAS_ID, 'p' => $this->pkg, 'o' => $this->app_origin], -5);
    $this->get('https://'.RUN_HOST."/api/v1/public/scorm/{$old}/p1.html")->assertStatus(403);
    $run = RunToken::make('run', ['c' => HUAYLAS_ID, 'p' => $this->pkg, 'o' => $this->app_origin], 60);   // otro tipo de permiso
    $this->get('https://'.RUN_HOST."/api/v1/public/scorm/{$run}/p1.html")->assertStatus(403);

    // Aislamiento en los dos sentidos.
    $this->get(str_replace('https://'.RUN_HOST, 'http://localhost', $d['url']))->assertStatus(404);
    $this->get('https://'.RUN_HOST.'/up')->assertStatus(404);
    $this->getJson('https://'.RUN_HOST.'/api/v1/aul/my', $w)->assertStatus(404);
    expect($this->getJson('https://'.RUN_HOST.'/api/v1/public/scorm/ping')->assertOk()->json('proof'))->toBe(ContentDomain::proof(RUN_HOST));
    $this->get('http://localhost/up');   // las rutas sin dominio vuelven al del sistema
    runLaunch($this, $e, $l, $w, ['origin' => 'https://malo.example.org'])->assertStatus(422);
    File::deleteDirectory(ContentController::cacheDir().'/'.basename((string) (glob(ContentController::cacheDir().'/'.$this->pkg.'-*')[0] ?? 'nada')));
});

it('retoma donde quedó, completa la lección y no pierde los espacios de los datos de pausa', function () {
    [$e, $l, $w] = runCourse($this, runZip('1.2', 2));
    $a = runLaunch($this, $e, $l, $w)->assertOk()->json('data');
    expect($a['part'])->toBe('I1')->and($a['cmi']['cmi.core.entry'])->toBe('ab-initio')->and($a['cmi']['cmi.core.lesson_status'])->toBe('not attempted');
    $r = runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'incomplete', 'cmi.suspend_data' => ' a=1; ', 'cmi.core.lesson_location' => '7', 'cmi.core.session_time' => '0000:10:00', 'cmi.core.exit' => 'suspend'])->assertOk()->json('data');
    expect($r['status'])->toBe('started')->and($r['lesson_done'])->toBeFalse()->and($r['missing'])->toContain('faltan 2');
    $b = runLaunch($this, $e, $l, $w)->assertOk()->json('data');
    expect($b['cmi']['cmi.suspend_data'])->toBe(' a=1; ')->and($b['cmi']['cmi.core.lesson_location'])->toBe('7')->and($b['cmi']['cmi.core.entry'])->toBe('resume')->and($b['cmi']['cmi.core.total_time'])->toBe('0000:10:00');
    $this->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/done", [], $w)->assertStatus(409);
    runCommit($this, $e, $l, $w, $b['run_token'], [], true)->assertOk()->assertJsonPath('data.status', 'done');   // 1.2 sin estado al cerrar: completado
    $c = runLaunch($this, $e, $l, $w)->assertOk()->json('data');
    expect($c['part'])->toBe('I2');
    runCommit($this, $e, $l, $w, $c['run_token'], ['cmi.core.lesson_status' => 'completed'], true)->assertOk()->assertJsonPath('data.lesson_done', true);
    $p = $this->getJson("/api/v1/aul/enrollments/{$e}", $w)->assertOk()->json('data');
    expect($p['enrollment']['status'])->toBe('completed')->and(array_column($p['lessons'][0]['scorm']['parts'], 'status'))->toBe(['done', 'done'])
        ->and($p['enrollment']['active_seconds_total'])->toBe(0);   // RN-AUL-48: el tiempo que declara el paquete no acredita
});

it('exige además la permanencia que mide el aula cuando la lección pide ambas', function () {
    [$e, $l, $w] = runCourse($this, runZip('2004 4th Edition'), 'both');
    $a = runLaunch($this, $e, $l, $w)->assertOk()->json('data');
    $r = runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.completion_status' => 'completed', 'cmi.success_status' => 'passed', 'cmi.score.scaled' => '0.9', 'cmi.session_time' => 'PT2H'])->assertOk()->json('data');
    expect($r['status'])->toBe('done')->and($r['lesson_done'])->toBeFalse()->and($r['missing'])->toContain('segundos de permanencia');
    DB::insert("insert into learning_activity_sessions (company_id, enrollment_id, lesson_id, client_session_id, started_at, last_heartbeat_at, last_heartbeat_seq, active_seconds) values (?, ?, ?, 'x', now(), now(), 1, 60)", [HUAYLAS_ID, $e, $l]);
    $this->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/done", [], $w)->assertOk()->assertJsonPath('data.status', 'completed');
});

it('desaprobado: ofrece otro intento, que usa la versión nueva del paquete; el anterior sigue con la suya', function () {
    [$e, $l, $w] = runCourse($this, runZip('1.2', 1, '<adlcp:masteryscore>80</adlcp:masteryscore>'));
    $a = runLaunch($this, $e, $l, $w)->json('data');
    runLaunch($this, $e, $l, $w, ['restart' => true])->assertStatus(409);
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'completed', 'cmi.core.score.raw' => '55'], true)->assertOk()->assertJsonPath('data.status', 'failed');
    $v2 = $this->post('/api/v1/aul/admin/scorm', ['file' => runZip(), 'replaces_package_id' => $this->pkg], $this->h)->assertCreated()->json('data.id');
    DB::update('update course_lessons set scorm_package_id = ? where id = ?', [$v2, $l]);
    runLaunch($this, $e, $l, $w)->assertOk()->assertJsonPath('data.attempt', 1);
    expect(DB::selectOne('select scorm_package_id as p from scorm_tracking where enrollment_id = ?', [$e])->p)->toBe($this->pkg);
    $b = runLaunch($this, $e, $l, $w, ['restart' => true])->assertOk()->assertJsonPath('data.attempt', 2)->json('data');
    expect(DB::selectOne('select scorm_package_id as p from scorm_tracking where enrollment_id = ? and attempt_number = 2', [$e])->p)->toBe($v2);
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'passed'])->assertStatus(409);   // el intento reemplazado ya no guarda
    runCommit($this, $e, $l, $w, $b['run_token'], ['cmi.core.lesson_status' => 'passed'])->assertOk()->assertJsonPath('data.lesson_done', true);
});

it('rechaza y cuenta los envíos vencidos o incoherentes, y el personal ve el seguimiento y reinicia', function () {
    [$e, $l, $w] = runCourse($this, runZip());
    $a = runLaunch($this, $e, $l, $w)->json('data');
    $row = fn () => DB::selectOne('select * from scorm_tracking where enrollment_id = ? order by attempt_number desc limit 1', [$e]);
    $late = RunToken::make('run', ['e' => $e, 'l' => $l, 'r' => $row()->id], -5);
    runCommit($this, $e, $l, $w, $late, ['cmi.core.lesson_status' => 'passed'])->assertStatus(409);
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'inventado'])->assertStatus(409);
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.session_time' => 'ayer'])->assertStatus(409);
    runCommit($this, $e, $l, $w, 'x.y', [])->assertStatus(409);
    expect($row()->lesson_status)->toBeNull()->and((int) $row()->rejected_commits_count)->toBe(3)->and((int) $row()->commits_count)->toBe(3);
    runCommit($this, $e, $l, $w, $a['run_token'], ['cmi.core.lesson_status' => 'incomplete', 'cmi.interactions.0.id' => 'p1', 'cmi.interactions.0.result' => 'correct'])->assertOk();

    $t = $this->getJson("/api/v1/aul/admin/scorm/{$this->pkg}/tracking", $this->h)->assertOk()->json('data.0');
    expect($t['person'])->toContain('Rosa')->and($t['rejected'])->toBe(3)->and($t['commits'])->toBe(4)->and($t['status'])->toBe('started');
    $this->getJson("/api/v1/aul/admin/scorm/{$this->pkg}/tracking", $w)->assertStatus(403);
    $this->postJson("/api/v1/aul/admin/scorm/tracking/{$e}/{$l}/reset", ['reason' => 'Se quedó en blanco'], $w)->assertStatus(403);
    $this->postJson("/api/v1/aul/admin/scorm/tracking/{$e}/{$l}/reset", [], $this->h)->assertStatus(422);
    $this->postJson("/api/v1/aul/admin/scorm/tracking/{$e}/{$l}/reset", ['reason' => 'Se quedó en blanco'], $this->h)->assertOk()->assertJsonPath('data.attempt', 2);
    runLaunch($this, $e, $l, $w)->assertOk()->assertJsonPath('data.attempt', 2)->assertJsonPath('data.cmi', fn ($c) => $c['cmi.suspend_data'] === '');
    $p = $this->postJson("/api/v1/aul/admin/scorm/{$this->pkg}/preview", ['origin' => $this->app_origin], $this->h)->assertOk()->json('data');
    expect($p)->not->toHaveKey('run_token')->and($p['parts'])->toHaveCount(1);
    $this->postJson("/api/v1/aul/admin/scorm/{$this->pkg}/preview", ['origin' => $this->app_origin], $w)->assertStatus(403);
});

it('sin el dominio, el curso ya publicado avisa y no abre', function () {
    [$e, $l, $w] = runCourse($this, runZip());
    AulaPlatform::set('aul.scorm_content_domain', AulaPlatform::UNSET, $this->owner);
    ContentDomain::forget();
    runLaunch($this, $e, $l, $w)->assertStatus(409)->assertJsonPath('type', fn ($t) => str_contains($t, 'scorm_domain_missing'));
    $this->getJson("/api/v1/aul/enrollments/{$e}", $w)->assertOk()->assertJsonPath('data.lessons.0.scorm.can_open', false);
});

it('entiende los tiempos de los dos estándares', function () {
    expect(Runtime::seconds('0001:30:05.5'))->toBe(5405)->and(Runtime::seconds('PT1H30M5.2S'))->toBe(5405)->and(Runtime::seconds('P1DT1S'))->toBe(86401)->and(Runtime::seconds('P'))->toBeNull()->and(Runtime::seconds('1:2'))->toBeNull();
});
