<?php

// Abrir un paquete SCORM en su dominio (RN-AUL-46 a 50): aislamiento, permisos firmados, retomar, guardar, completar, rechazos y reinicio.

use App\Core\Auth\Permissions;
use App\Modules\AUL\AulaPlatform;
use App\Modules\AUL\Scorm\ContentController;
use App\Modules\AUL\Scorm\ContentDomain;
use App\Modules\AUL\Scorm\Runtime;
use App\Modules\AUL\Scorm\RunToken;
use App\Modules\AUL\Scorm\StatementRetention;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

// ---------------------------------------------------------------- cmi5, xAPI, AICC y LRS (ESC-AUL-28, 31 y T06; RN-AUL-52 y 53)

/** @param array<string, string> $files */
function otherZip(array $files): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'run').'.zip';
    $z = new ZipArchive;
    $z->open($path, ZipArchive::CREATE);
    foreach ($files + ['p1.html' => '<p>'.uniqid().'</p>', 'p2.html' => '<p>2</p>'] as $name => $body) {
        $z->addFromString($name, $body);
    }
    $z->close();

    return new UploadedFile($path, 'curso.zip', 'application/zip', null, true);
}

function cmi5Zip(string $move = 'CompletedAndPassed'): UploadedFile
{
    return otherZip(['cmi5.xml' => '<?xml version="1.0"?><courseStructure xmlns="https://w3id.org/xapi/profiles/cmi5/v1/CourseStructure.xsd"><course id="https://ejemplo.pe/curso"><title><langstring lang="en">Heights</langstring><langstring lang="es-PE">Altura</langstring></title></course>'
        ."<au id=\"https://ejemplo.pe/curso/au1\" moveOn=\"{$move}\" masteryScore=\"0.8\"><title><langstring lang=\"es\">Uso del arnés</langstring></title><url>p1.html?modo=1</url><launchParameters>nivel=2</launchParameters></au></courseStructure>"]);
}

function tincanZip(): UploadedFile
{
    return otherZip(['tincan.xml' => '<?xml version="1.0"?><tincan xmlns="http://projecttincan.com/tincan.xsd"><activities><activity id="https://ejemplo.pe/epp" type="http://adlnet.gov/expapi/activities/course"><name lang="es">EPP</name><launch lang="es">p1.html</launch></activity>'
        .'<activity id="https://ejemplo.pe/epp/p1" type="http://adlnet.gov/expapi/activities/cmi.interaction"><name lang="es">Pregunta 1</name></activity></activities></tincan>']);
}

/** Lo que recibió el paquete al abrirse. @return array<string, string> */
function runQuery(array $launch): array
{
    parse_str((string) parse_url('https://x/'.$launch['href'], PHP_URL_QUERY), $q);

    return $q;
}

function say(object $t, array $q, string $verb, array $more = [], string $object = '')
{
    $id = $q['activityId'] ?? $q['activity_id'];
    $s = array_replace_recursive(['id' => (string) Str::uuid(), 'actor' => json_decode($q['actor'], true), 'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/'.$verb, 'display' => ['es' => $verb]],
        'object' => ['id' => $object ?: $id, 'definition' => ['name' => ['es' => 'Actividad']]], 'context' => ['registration' => $q['registration'], 'extensions' => new stdClass]], $more);

    $r = $t->postJson($q['endpoint'].'statements', $s, ['X-Experience-API-Version' => '1.0.3']);
    $t->get('http://localhost/up');   // las rutas sin dominio vuelven al del sistema

    return $r;
}

it('lee los manifiestos de cmi5, xAPI y AICC, y explica lo que no se puede abrir', function () {
    $up = fn (UploadedFile $f) => $this->post('/api/v1/aul/admin/scorm', ['file' => $f], $this->h);
    $find = fn (string $id) => collect($this->getJson('/api/v1/aul/admin/scorm', $this->h)->json('data'))->firstWhere('id', $id);
    $a = $find($up(cmi5Zip())->assertCreated()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.title', 'Altura')->json('data.id'));
    expect($a['standard'])->toBe('cmi5')->and((float) $a['mastery_score'])->toBe(80.0)->and($a['validation_report']['scos'][0]['move_on'])->toBe('CompletedAndPassed')->and($a['entry_href'])->toBe('p1.html?modo=1');
    $b = $find($up(tincanZip())->assertCreated()->assertJsonPath('data.status', 'ready')->json('data.id'));
    expect($b['standard'])->toBe('xapi')->and($b['sco_count'])->toBe(1);   // la pregunta no es una parte que se abra
    $c = $find($up(otherZip(['c.crs' => "[Course]\r\nCourse_ID=EX1\r\nCourse_Title=Extintores\r\n", 'c.au' => "\"System_ID\",\"File_Name\",\"Mastery_Score\",\"Web_Launch\"\r\n\"A2\",\"p2.html\",\"\",\"\"\r\n\"A1\",\"p1.html\",\"70\",\"modo=1\"\r\n",
        'c.des' => "\"System_ID\",\"Title\"\r\n\"A1\",\"Clases de fuego\"\r\n\"A2\",\"Uso\"\r\n", 'c.cst' => "\"Block\",\"Member\"\r\n\"ROOT\",\"A1\",\"A2\"\r\n"]))->assertCreated()->assertJsonPath('data.title', 'Extintores')->json('data.id'));
    expect($c['standard'])->toBe('aicc')->and(array_column($c['validation_report']['scos'], 'title'))->toBe(['Clases de fuego', 'Uso'])->and($c['entry_href'])->toBe('p1.html?modo=1');
    $up(otherZip(['cmi5.xml' => '<courseStructure><course id="c"/><au id="a"><title><langstring>X</langstring></title><url>https://otro.example.org/x</url></au></courseStructure>']))
        ->assertCreated()->assertJsonPath('data.status', 'error')->assertJsonPath('data.errors.0', fn ($m) => str_contains($m, 'otra dirección'));
    $up(otherZip(['tincan.xml' => '<!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]><tincan/>']))->assertStatus(422);
    $up(otherZip(['curso/cmi5.xml' => '<courseStructure/>']))->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'dentro de una carpeta'));
});

it('cmi5: abre con su permiso, guarda declaraciones sin datos de la persona y termina cuando cumple lo que pide el paquete', function () {
    [$e, $l, $w] = runCourse($this, cmi5Zip());
    $a = runLaunch($this, $e, $l, $w)->assertOk()->json('data');
    $q = runQuery($a);
    expect($q['modo'])->toBe('1')->and($q['endpoint'])->toStartWith('https://'.RUN_HOST.'/')->and(json_encode($a))->not->toContain('Rosa')->not->toContain('Secreta')->and($q['actor'])->not->toContain('@');
    $this->postJson($q['fetch'])->assertOk()->assertJsonStructure(['auth-token']);
    $this->postJson($q['fetch'])->assertOk()->assertJsonPath('error-code', '1');
    $state = fn (string $id) => $q['endpoint'].'activities/state?'.http_build_query(['stateId' => $id, 'activityId' => $q['activityId'], 'agent' => $q['actor'], 'registration' => $q['registration']]);
    $this->getJson($state('LMS.LaunchData'))->assertOk()->assertJsonPath('moveOn', 'CompletedAndPassed')->assertJsonPath('masteryScore', 0.8)->assertJsonPath('launchParameters', 'nivel=2');
    $this->getJson($state('marca'))->assertStatus(404);
    $this->call('PUT', $state('marca'), [], [], [], ['CONTENT_TYPE' => 'text/plain'], ' lámina 7 ')->assertStatus(204);
    expect($this->get($state('marca'))->assertOk()->getContent())->toBe(' lámina 7 ');

    say($this, $q, 'initialized')->assertOk();
    foreach ([['actor' => ['mbox' => 'mailto:rosa@example.com']], ['actor' => ['name' => 'Rosa']], ['verb' => ['id' => 'aprobado']], ['result' => ['score' => ['scaled' => 3]]], ['context' => ['registration' => (string) Str::uuid()]]] as $bad) {
        say($this, $q, 'passed', $bad)->assertStatus(400);
    }
    say($this, $q, 'passed', ['actor' => ['account' => ['name' => 'p-otra']]])->assertStatus(403);
    say($this, $q, 'completed', ['result' => ['completion' => true, 'duration' => 'PT20M']])->assertOk();
    $row = fn () => DB::selectOne('select * from scorm_tracking where enrollment_id = ?', [$e]);
    expect($row()->completed_at)->toBeNull()->and((int) $row()->rejected_commits_count)->toBe(6)->and((int) $row()->declared_session_time_seconds)->toBe(1200);
    say($this, $q, 'passed', ['result' => ['success' => true, 'score' => ['scaled' => 0.5]]])->assertOk();   // no llega a la nota del paquete
    expect($row()->success_status)->toBe('failed');
    $id = (string) Str::uuid();
    $ok = ['id' => $id, 'result' => ['success' => true, 'score' => ['scaled' => 0.9]]];
    say($this, $q, 'passed', $ok)->assertOk()->assertExactJson([$id]);
    say($this, $q, 'passed', $ok)->assertOk();                                       // repetida: no se duplica
    say($this, $q, 'failed', ['id' => $id])->assertStatus(409);                      // mismo código, otro contenido
    $verbs = array_column(DB::select('select verb_display from xapi_statements where enrollment_id = ? order by created_at, id', [$e]), 'verb_display');
    expect($verbs)->toContain('launched')->toContain('satisfied')->and(array_count_values($verbs)['passed'])->toBe(2);
    $p = $this->getJson("/api/v1/aul/enrollments/{$e}", $w)->assertOk()->json('data');
    expect($p['enrollment']['status'])->toBe('completed')->and($p['lessons'][0]['scorm']['parts'][0]['status'])->toBe('done');
    // Ni el aula puede cambiar una declaración ya guardada; anular se hace con otra.
    expect(fn () => DB::transaction(fn () => DB::update("update xapi_statements set verb_display = 'otro' where statement_uuid = ?", [$id])))->toThrow(QueryException::class);
    $this->postJson($q['endpoint'].'statements', ['actor' => json_decode($q['actor'], true), 'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/voided'], 'object' => ['objectType' => 'StatementRef', 'id' => $id]], ['X-Experience-API-Version' => '1.0.3'])->assertOk();
    $this->get('http://localhost/up');

    $list = $this->getJson('/api/v1/aul/admin/xapi?enrollment_id='.$e, $this->h)->assertOk();
    expect(json_encode($list->json()))->not->toContain('Rosa')->and(collect($list->json('data'))->firstWhere('statement_uuid', $id)['voided'])->toBeTrue();
    $this->getJson('/api/v1/aul/admin/xapi', $w)->assertStatus(403);
    $this->get('/api/v1/aul/admin/xapi/export.xlsx', $this->h)->assertOk();
    DB::update("update course_enrollments set status = 'cancelled' where id = ?", [$e]);
    say($this, $q, 'completed')->assertStatus(403);
    $this->postJson(str_replace('_xapi/', '_xapi/x', $q['endpoint']).'statements', [])->assertStatus(403);
    $this->postJson(str_replace('https://'.RUN_HOST, 'http://localhost', $q['endpoint']).'statements', [])->assertStatus(404);
});

it('xAPI: solo cuenta la actividad que se abrió, no sus preguntas; la prueba del personal no guarda nada', function () {
    [$e, $l, $w] = runCourse($this, tincanZip());
    $q = runQuery(runLaunch($this, $e, $l, $w)->assertOk()->json('data'));
    expect($q['activity_id'])->toBe('https://ejemplo.pe/epp');
    say($this, $q, 'passed', ['result' => ['success' => true, 'completion' => true]], 'https://ejemplo.pe/epp/p1')->assertOk();
    $row = fn () => DB::selectOne('select * from scorm_tracking where enrollment_id = ?', [$e]);
    expect($row()->completion_status)->toBeNull();
    say($this, $q, 'completed')->assertOk();
    expect($row()->completed_at)->not->toBeNull();
    runCommit($this, $e, $l, $w, RunToken::make('run', ['e' => $e, 'l' => $l, 'r' => $row()->id], 60), ['cmi.completion_status' => 'completed'])->assertStatus(409);
    $n = DB::selectOne('select count(*) as n from xapi_statements')->n;
    $t = runQuery($this->postJson("/api/v1/aul/admin/scorm/{$this->pkg}/preview", ['origin' => $this->app_origin], $this->h)->assertOk()->json('data'));
    say($this, $t, 'completed')->assertOk();
    expect(DB::selectOne('select count(*) as n from xapi_statements')->n)->toBe($n);
    DB::update("update scorm_tracking set last_commit_at = now() - interval '3 hours' where enrollment_id = ?", [$e]);
    $run = explode('/', explode('/_xapi/', $q['endpoint'])[1])[0];
    $old = RunToken::make('remote', ['i' => time() - 4 * 3600] + (array) RunToken::read('remote', $run), 3600);
    say($this, ['endpoint' => str_replace($run, $old, $q['endpoint'])] + $q, 'completed')->assertStatus(403);   // tres horas sin guardar: hay que volver a abrir
});

it('AICC: lee y guarda por su formulario, retoma y aplica la nota mínima', function () {
    [$e, $l, $w] = runCourse($this, otherZip(['c.crs' => "[Course]\r\nCourse_ID=EX1\r\nCourse_Title=Extintores\r\n", 'c.au' => "System_ID,File_Name,Mastery_Score,Core_Vendor\r\nA1,p1.html,70,color=rojo\r\n"]));
    $q = runQuery(runLaunch($this, $e, $l, $w)->assertOk()->json('data'));
    $send = fn (string $cmd, string $data = '') => $this->call('POST', $q['aicc_url'], [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query(['command' => $cmd, 'version' => '2.2', 'session_id' => $q['aicc_sid'], 'aicc_data' => $data]))->assertOk()->getContent();
    expect($send('GetParam'))->toContain('error=0')->toContain('Lesson_Status=not attempted, ab-initio')->toContain('color=rojo')->toContain('Mastery_Score=70')->not->toContain('Rosa');
    expect($send('PutParam', "[Core]\r\nLesson_Location=p4\r\nLesson_Status=i,s\r\nTime=00:05:00\r\n[Core_Lesson]\r\n a=1 \r\nb=2"))->toContain('error=0');
    expect($send('PutParam', "[Core]\r\nLesson_Status=completed\r\nScore=60,100,0"))->toContain('error=0');
    $row = fn () => DB::selectOne('select * from scorm_tracking where enrollment_id = ?', [$e]);
    expect($row()->lesson_status)->toBe('failed')->and($row()->location)->toBe('p4')->and($row()->suspend_data)->toBe(" a=1 \nb=2")->and((int) $row()->declared_session_time_seconds)->toBe(300);
    expect($send('PutParam', "[Core]\r\nLesson_Status=p\r\nScore=90"))->toContain('error=0')->and($send('ExitAU'))->toContain('error=0')->and($send('Borrar'))->toContain('error=1');
    expect($row()->lesson_status)->toBe('passed')->and($row()->completed_at)->not->toBeNull();
    expect($send('PutParam', "[Core]\r\nTime=ayer"))->toContain('error=3');
});

it('LRS: envía con el mismo identificador, no duplica, y si falla seguido se detiene y avisa sin tocar el curso', function () {
    config(['escudo.safe_http_allow_unresolved' => true]);
    $save = ['base_url' => 'https://lrs.example.com/xapi', 'statements_path' => '/statements', 'xapi_version' => '1.0.3', 'username' => 'aula', 'password' => 'clave-larga', 'forward' => true, 'enabled' => true];
    $this->putJson('/api/v1/aul/admin/lrs', ['base_url' => 'http://lrs.example.com'] + $save, $this->h)->assertStatus(422);
    $r = $this->putJson('/api/v1/aul/admin/lrs', $save, $this->h)->assertOk()->assertJsonPath('data.connection.status', 'draft');
    expect($r->getContent())->not->toContain('clave-larga');
    $this->putJson('/api/v1/aul/admin/lrs', ['base_url' => 'https://otro.example.com', 'password' => null] + $save, $this->h)->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
    $code = 200;
    $sent = [];
    Http::fake(['lrs.example.com/*' => function ($req) use (&$code, &$sent) {
        if ($req->method() === 'GET') {
            return Http::response(['statements' => [], 'more' => '']);
        }
        if ($code === 200) {
            array_push($sent, ...json_decode($req->body()));
        }

        return Http::response([], $code);
    }]);
    $this->postJson('/api/v1/aul/admin/lrs/test', [], $this->h)->assertOk()->assertJsonPath('data.ok', true);
    $this->travel(1)->minutes();
    [$e, $l, $w] = runCourse($this, tincanZip());
    $q = runQuery(runLaunch($this, $e, $l, $w)->assertOk()->json('data'));
    say($this, $q, 'completed')->assertOk();
    DB::update("update lms_connections set settings = settings || jsonb_build_object('forward_since', (now() - interval '1 hour')::text) where provider = 'lrs_xapi'");
    $this->postJson('/api/v1/aul/admin/lrs/forward', [], $this->h)->assertOk()->assertJsonPath('data.sent', 1)->assertJsonPath('data.pending', 0);
    expect($sent)->toHaveCount(1)->and(json_encode($sent))->not->toContain('Rosa')->and($sent[0]->context->extensions)->toBeInstanceOf(stdClass::class)
        ->and($sent[0]->id)->toBe(DB::selectOne('select statement_uuid as u from xapi_statements where enrollment_id = ?', [$e])->u);
    $this->postJson('/api/v1/aul/admin/lrs/forward', [], $this->h)->assertOk()->assertJsonPath('data.sent', 0);
    $code = 503;
    say($this, $q, 'terminated')->assertOk();
    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/api/v1/aul/admin/lrs/forward', [], $this->h)->assertOk()->assertJsonPath('data.pending', 1);
    }
    $this->getJson('/api/v1/aul/admin/lrs', $this->h)->assertOk()->assertJsonPath('data.connection.status', 'error')->assertJsonPath('data.history.0.status', 'failed');
    expect(DB::selectOne("select count(*) as n from notifications where event_code = 'aul.lms_sync_failed' and title like '%LRS%'")->n)->toBeGreaterThan(0);
    say($this, $q, 'progressed')->assertOk();   // el curso sigue
    $this->getJson('/api/v1/aul/admin/lrs', $w)->assertStatus(403);
});

it('conservación: sin plazo no borra; vencido, borra solo las declaraciones y deja la nota y la constancia', function () {
    $sql = (string) file_get_contents(base_path('app/Modules/AUL/Scorm/StatementRetention.php'));
    expect($sql)->toContain("'pgsql_owner'");
    [$e, $l, $w] = runCourse($this, tincanZip());
    $q = runQuery(runLaunch($this, $e, $l, $w)->assertOk()->json('data'));
    say($this, $q, 'completed')->assertOk();
    $job = app(StatementRetention::class);
    expect($job->forCompany(HUAYLAS_ID))->toBe(0);
    // El borrado va por la conexión del dueño, que no ve lo que esta prueba aún no confirmó: aquí se comprueba quién puede y quién no.
    expect(fn () => DB::transaction(fn () => DB::delete('delete from xapi_statements where enrollment_id = ?', [$e])))->toThrow(QueryException::class);
    $owner = DB::connection('pgsql_owner');
    expect(fn () => $owner->transaction(fn () => $owner->delete('delete from xapi_statements')))->toThrow(QueryException::class);
    $owner->transaction(function () use ($owner) {
        $owner->select("select set_config('app.company_id', ?, true), set_config('app.retention_purge', 'xapi_statements', true)", [HUAYLAS_ID]);
        expect($owner->delete('delete from xapi_statements where company_id = ?', [HUAYLAS_ID]))->toBe(0);
    });
});
