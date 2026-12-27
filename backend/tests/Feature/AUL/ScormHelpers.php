<?php

// Ayudantes para probar paquetes SCORM dentro de un curso (ScormRunTest y PackageGradeTest).

use App\Core\Auth\Permissions;
use App\Modules\AUL\AulaPlatform;
use App\Modules\AUL\Scorm\ContentDomain;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

const RUN_HOST = 'contenido-prueba.example.org';

function runSetUp(object $t): void
{
    $GLOBALS['sus_tokens'] = [];
    Event::listen(RequestHandled::class, fn () => app('auth')->forgetGuards());
    $db = DB::connection('platform');
    $t->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $t->owner = $db->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    $t->domain = AulaPlatform::get('aul.scorm_content_domain');
    AulaPlatform::set('aul.scorm_content_domain', RUN_HOST, $t->owner);
    ContentDomain::forget();
    Permissions::flush();
    $t->app_origin = rtrim((string) config('escudo.frontend_url'), '/');
    $t->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID) + ['Accept' => 'application/json'];
}

function runTearDown(object $t): void
{
    DB::connection('pgsql')->rollBack(0);
    AulaPlatform::set('aul.scorm_content_domain', $t->domain ?? AulaPlatform::UNSET, $t->owner);
    ContentDomain::forget();
    $db = DB::connection('platform');
    foreach ($t->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
}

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
