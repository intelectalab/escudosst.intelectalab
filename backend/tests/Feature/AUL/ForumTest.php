<?php

// Foros del curso (M-AUL RN-AUL-54 a 62, ESC-AUL-32 a 35): quién entra, moderación previa y posterior, edición con copia del original,
// reportes que ocultan, participación que completa la lección, plazo de respuesta con aviso, suscripciones, reporte e indicadores.

use App\Core\Auth\Permissions;
use App\Modules\AUL\AulAlerts;
use App\Modules\DSH\Services\KpiService;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    // Cada petición de la prueba puede ser de otra persona: la sesión anterior no se arrastra.
    Event::listen(RequestHandled::class, fn () => app('auth')->forgetGuards());
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->course = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Trabajo en altura '.uniqid(), 'hours' => 2, 'category' => 'Alto riesgo'], $this->h)->assertCreated()->json('data.id');
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function forumDb(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);

    return $fn();
}

/** Da a una cuenta de prueba un rol en la empresa. @return array{0: string, 1: array<string, string>, 2: ?string} usuario, cabeceras y trabajador */
function forumMember(object $t, string $email, string $role): array
{
    $worker = $role === 'worker'
        ? $t->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(40000000, 79999999), 'first_name' => 'Foro', 'paternal_last_name' => 'Aula'], $t->h)->assertCreated()->json('data.id') : null;
    $uid = forumDb(function () use ($email, $role, $worker) {
        $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
        DB::insert("insert into memberships (company_id, user_id, role_id, worker_id, status, accepted_at) select ?, ?, id, ?, 'active', now() from roles where account_id is null and code = ?", [HUAYLAS_ID, $uid, $worker, $role]);
        $worker && DB::update('update workers set user_id = ? where id = ?', [$uid, $worker]);

        return $uid;
    });
    Permissions::flush();

    return [$uid, authHeaders(tokenFor($email), HUAYLAS_ID), $worker];
}

function forumTrainer(object $t, string $email): array
{
    $m = forumMember($t, $email, 'trainer');
    forumDb(fn () => DB::insert('insert into trainer_permissions (company_id, trainer_user_id, course_id) values (?, ?, ?)', [HUAYLAS_ID, $m[0], $t->course]));

    return $m;
}

/** Publica el curso y matricula. @return list<string> matrículas */
function forumEnroll(object $t, string ...$workers): array
{
    $t->postJson("/api/v1/aul/admin/courses/{$t->course}/lessons", ['lesson_type' => 'text', 'title' => 'Lectura', 'content_html' => '<p>Hola</p>', 'is_required' => false], $t->h)->assertCreated();
    if (! forumDb(fn () => DB::selectOne("select 1 as ok from course_lessons where course_id = ? and is_required and deleted_at is null", [$t->course]))) {
        $t->postJson("/api/v1/aul/admin/courses/{$t->course}/lessons", ['lesson_type' => 'text', 'title' => 'Cierre', 'content_html' => '<p>Fin</p>'], $t->h)->assertCreated();
    }
    $t->postJson("/api/v1/aul/admin/courses/{$t->course}/publish", ['publish' => true], $t->h)->assertOk();

    return forumDb(fn () => array_map(fn ($w) => DB::selectOne("insert into course_enrollments (company_id, course_id, worker_id, source, status, enrolled_at) values (?, ?, ?, 'manual', 'enrolled', now()) returning id",
        [HUAYLAS_ID, $t->course, $w])->id, $workers));
}

function forumNew(object $t, array $v = []): string
{
    return $t->postJson("/api/v1/aul/admin/courses/{$t->course}/forums", $v + ['title' => 'Consultas'], $t->h)->assertCreated()->json('data.id');
}

function forumNotices(string $event, ?string $user = null): array
{
    return forumDb(fn () => DB::select('select * from notifications where event_code = ?'.($user ? ' and recipient_user_id = ?' : '').' order by created_at', $user ? [$event, $user] : [$event]));
}

it('solo entran los matriculados, el capacitador del curso y la administración del aula', function () {
    [, $worker, $wid] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    $f = forumNew($this);
    $draft = forumNew($this, ['title' => 'Aún no', 'status' => 'draft']);
    $this->getJson("/api/v1/aul/forums/{$f}", $worker)->assertStatus(404);
    $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Hola a todos', 'body' => 'x'], $worker)->assertStatus(404);
    forumEnroll($this, $wid);

    expect(array_column($this->getJson('/api/v1/aul/forums/mine', $worker)->assertOk()->json('data'), 'id'))->toBe([$f]);
    $this->getJson("/api/v1/aul/forums/{$f}", $worker)->assertOk()->assertJsonPath('data.forum.staff', false)->assertJsonPath('data.can.moderate', null);
    $this->getJson("/api/v1/aul/forums/{$draft}", $worker)->assertStatus(404);
    $this->getJson('/api/v1/aul/admin/forums', $worker)->assertStatus(403);
    $this->getJson('/api/v1/aul/admin/forums/moderation', $worker)->assertStatus(403);
    $this->postJson("/api/v1/aul/admin/courses/{$this->course}/forums", ['title' => 'Otro'], $worker)->assertStatus(403);

    // El capacitador de otro curso no lo ve; al asignarle este, sí.
    [$uid, $trainer] = forumMember($this, ESENCIAL_EMAIL, 'trainer');
    $this->getJson("/api/v1/aul/forums/{$f}", $trainer)->assertStatus(404);
    expect($this->getJson('/api/v1/aul/admin/forums', $trainer)->assertOk()->json('data'))->toBe([]);
    forumDb(fn () => DB::insert('insert into trainer_permissions (company_id, trainer_user_id, course_id) values (?, ?, ?)', [HUAYLAS_ID, $uid, $this->course]));
    $this->getJson("/api/v1/aul/forums/{$f}", $trainer)->assertOk()->assertJsonPath('data.forum.staff', true);
    expect($this->getJson('/api/v1/aul/admin/forums', $trainer)->json('data'))->toHaveCount(2);

    // Matrícula anulada: pierde el acceso.
    forumDb(fn () => DB::update("update course_enrollments set status = 'cancelled' where course_id = ?", [$this->course]));
    $this->getJson("/api/v1/aul/forums/{$f}", $worker)->assertStatus(404);
});

it('una consulta se responde, se marca como respuesta y avisa a los suscriptores sin el texto', function () {
    [$wUser, $worker, $wid] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    [$tUser, $trainer] = forumTrainer($this, ESENCIAL_EMAIL);
    forumEnroll($this, $wid);
    $f = forumNew($this);

    $t = $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => '¿Cada cuánto reviso el arnés?', 'body' => "<script>alert(1)</script>\nMi texto privado"], $worker)->assertCreated()->assertJsonPath('data.status', 'published')->json('data.id');
    $n = forumNotices('aul.forum_reply', $tUser);
    expect($n)->toHaveCount(1)->and($n[0]->link)->toBe("/m/aul/foros/{$f}?tema={$t}")->and($n[0]->body)->toContain('arnés')->not->toContain('privado')
        ->and(forumNotices('aul.forum_reply', $wUser))->toBe([]);   // nunca al propio autor

    $row = $this->getJson("/api/v1/aul/forums/{$f}", $trainer)->assertOk()->json('data.threads.0');
    expect($row['due_at'])->not->toBeNull()->and($row['answered'])->toBeFalse();
    expect($this->getJson('/api/v1/aul/admin/forums/unanswered', $trainer)->assertOk()->json('data.0.id'))->toBe($t);

    $p = $this->postJson("/api/v1/aul/forums/threads/{$t}/posts", ['body' => 'Antes de cada uso.'], $trainer)->assertCreated()->json('data.id');
    expect(forumNotices('aul.forum_reply', $wUser)[0]->link)->toBe("/mi/foros/{$f}?tema={$t}")
        ->and($this->getJson('/api/v1/aul/admin/forums/unanswered', $trainer)->json('data'))->toBe([]);
    $this->postJson("/api/v1/aul/forums/posts/{$p}/answer", [], $worker)->assertStatus(404);
    $this->postJson("/api/v1/aul/forums/posts/{$p}/answer", [], $trainer)->assertOk()->assertJsonPath('data.is_answer', true);

    $c = $this->getJson("/api/v1/aul/forums/threads/{$t}", $worker)->assertOk()->json('data');
    expect($c['posts'])->toHaveCount(2)->and($c['posts'][0]['body'])->toContain('<script>')   // se guarda y se muestra como texto
        ->and($c['posts'][1]['is_answer'])->toBeTrue()->and($c['posts'][1]['staff_answer'])->toBeTrue()->and($c['posts'][0])->not->toHaveKey('original_body');

    // Fijar, cerrar y mover son del personal.
    $this->postJson("/api/v1/aul/forums/threads/{$t}/state", ['action' => 'close'], $worker)->assertStatus(403);
    $this->postJson("/api/v1/aul/forums/threads/{$t}/state", ['action' => 'close'], $trainer)->assertOk();
    $this->postJson("/api/v1/aul/forums/threads/{$t}/posts", ['body' => 'Una más'], $worker)->assertStatus(409);
    $this->postJson("/api/v1/aul/forums/threads/{$t}/state", ['action' => 'open'], $trainer)->assertOk();
    $other = forumNew($this, ['title' => 'General', 'forum_type' => 'general']);
    $this->postJson("/api/v1/aul/forums/threads/{$t}/state", ['action' => 'move', 'forum_id' => $other], $trainer)->assertOk();
    $all = collect($this->getJson("/api/v1/aul/admin/forums?course_id={$this->course}", $this->h)->json('data'))->keyBy('id');
    expect($all[$other]['posts_count'])->toBe(2)->and($all[$f]['threads_count'])->toBe(0);
});

it('con moderación previa la lección no se completa hasta que aprueban los mensajes', function () {
    [$wUser, $worker, $wid] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    $l = $this->postJson("/api/v1/aul/admin/courses/{$this->course}/lessons", ['lesson_type' => 'forum', 'title' => 'Comparte tu experiencia', 'min_posts' => 2], $this->h)->assertCreated()->json('data.id');
    $f = $this->getJson("/api/v1/aul/admin/forums?course_id={$this->course}", $this->h)->json('data.0');
    expect($f['lesson_id'])->toBe($l)->and($f['min_posts_for_completion'])->toBe(2);
    $this->putJson("/api/v1/aul/admin/forums/{$f['id']}", ['moderation' => 'before', 'counts_for_completion' => true, 'min_posts_for_completion' => 2], $this->h)->assertOk();
    $this->putJson("/api/v1/aul/admin/forums/{$f['id']}", ['counts_for_completion' => true], $this->h)->assertStatus(422);
    // Otra lección obligatoria: el curso sigue abierto después de cumplir el foro.
    $this->postJson("/api/v1/aul/admin/courses/{$this->course}/lessons", ['lesson_type' => 'text', 'title' => 'Cierre', 'content_html' => '<p>Fin</p>'], $this->h)->assertCreated();
    [$e] = forumEnroll($this, $wid);

    $t = $this->postJson("/api/v1/aul/forums/{$f['id']}/threads", ['title' => 'Mi experiencia', 'body' => 'Uno'], $worker)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->postJson("/api/v1/aul/forums/{$f['id']}/threads", ['title' => 'Otra experiencia', 'body' => 'Dos'], $worker)->assertCreated();
    expect(forumNotices('aul.forum_reply'))->toBe([])->and(forumNotices('aul.forum_pending'))->not->toBe([]);
    $lesson = fn () => collect($this->getJson("/api/v1/aul/enrollments/{$e}", $worker)->assertOk()->json('data.lessons'))->firstWhere('id', $l);
    expect($lesson()['done'])->toBeFalse()->and($lesson()['forum']['missing'])->toContain('2 mensajes');
    $this->postJson("/api/v1/aul/enrollments/{$e}/lessons/{$l}/done", [], $worker)->assertStatus(409);

    $tray = $this->getJson('/api/v1/aul/admin/forums/moderation', $this->h)->assertOk()->json('data');
    expect($tray['pending'])->toHaveCount(2);
    $this->postJson("/api/v1/aul/forums/posts/{$tray['pending'][0]['id']}/moderate", ['decision' => 'approve'], $worker)->assertStatus(403);
    $this->postJson("/api/v1/aul/forums/posts/{$tray['pending'][0]['id']}/moderate", ['decision' => 'reject'], $this->h)->assertStatus(422);   // sin motivo
    foreach ($tray['pending'] as $p) {
        $this->postJson("/api/v1/aul/forums/posts/{$p['id']}/moderate", ['decision' => 'approve'], $this->h)->assertOk();
    }
    expect($lesson()['done'])->toBeTrue()->and(forumNotices('aul.forum_moderated', $wUser))->toHaveCount(2);
    $this->postJson("/api/v1/aul/forums/posts/{$tray['pending'][0]['id']}/moderate", ['decision' => 'reject', 'reason' => 'Tarde'], $this->h)->assertStatus(409);

    // Un mensaje oculto deja de contar; el hilo conserva el lugar y el autor ve el motivo.
    $first = $this->getJson("/api/v1/aul/forums/threads/{$t}", $worker)->json('data.posts.0.id');
    $this->postJson("/api/v1/aul/forums/posts/{$first}/moderate", ['decision' => 'hide', 'reason' => 'Fuera de tema'], $this->h)->assertOk();
    expect($lesson()['done'])->toBeFalse()
        ->and($this->getJson("/api/v1/aul/forums/threads/{$t}", $worker)->assertOk()->json('data.posts.0.reason'))->toBe('Fuera de tema');
    $audit = forumDb(fn () => DB::selectOne("select changes from audit_logs where entity_id = ? and action = 'aul.forum_post_moderated' order by id desc limit 1", [$first]));
    expect($audit->changes)->toContain('hidden');
});

it('el autor corrige dentro de la ventana y queda el texto original', function () {
    [, $worker, $wid] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    [, $trainer] = forumTrainer($this, ESENCIAL_EMAIL);
    forumEnroll($this, $wid);
    $t = $this->postJson('/api/v1/aul/forums/'.forumNew($this).'/threads', ['title' => 'Una duda', 'body' => 'Texto con herror'], $worker)->assertCreated()->json('data.id');
    $p = $this->getJson("/api/v1/aul/forums/threads/{$t}", $worker)->json('data.posts.0');
    expect($p['edit_seconds_left'])->toBeGreaterThan(800);
    $this->putJson("/api/v1/aul/forums/posts/{$p['id']}", ['body' => 'Texto con error'], $trainer)->assertStatus(403);
    $this->putJson("/api/v1/aul/forums/posts/{$p['id']}", ['body' => 'Texto sin error'], $worker)->assertOk();
    $s = $this->getJson("/api/v1/aul/forums/threads/{$t}", $trainer)->json('data.posts.0');
    expect($s['original_body'])->toBe('Texto con herror')->and($s['edit_count'])->toBe(1)->and($s['edited_at'])->not->toBeNull()->and($s['body'])->toBe('Texto sin error');

    forumDb(fn () => DB::update("update forum_posts set created_at = now() - interval '16 minutes' where id = ?", [$p['id']]));
    $this->putJson("/api/v1/aul/forums/posts/{$p['id']}", ['body' => 'Tarde'], $worker)->assertStatus(409);
});

it('al llegar al límite de reportes el mensaje se oculta hasta que un moderador decide', function () {
    [$aUser, $a, $wa] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    [, $b, $wb] = forumMember($this, ESENCIAL_EMAIL, 'worker');
    forumEnroll($this, $wa, $wb);
    companyParamForTests(HUAYLAS_ID, 'aul.forum_reports_to_hide', '2', 'integer');
    $f = forumNew($this);
    $t = $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Un tema', 'body' => 'El DNI de Juan es 12345678'], $a)->assertCreated()->json('data.id');
    $p = $this->getJson("/api/v1/aul/forums/threads/{$t}", $b)->json('data.posts.0.id');

    $this->postJson("/api/v1/aul/forums/posts/{$p}/report", ['reason' => 'spam'], $a)->assertStatus(409);   // el suyo no
    $this->postJson("/api/v1/aul/forums/posts/{$p}/report", ['reason' => 'personal_data'], $b)->assertCreated()->assertJsonPath('data.hidden', false);
    $this->postJson("/api/v1/aul/forums/posts/{$p}/report", ['reason' => 'personal_data'], $b)->assertStatus(409);   // dos veces no
    $this->postJson("/api/v1/aul/forums/posts/{$p}/report", ['reason' => 'offensive'], $this->h)->assertCreated()->assertJsonPath('data.hidden', true);
    $this->getJson("/api/v1/aul/forums/threads/{$t}", $b)->assertStatus(404);   // el primer mensaje arrastra al tema
    expect(forumNotices('aul.forum_reported'))->not->toBe([]);
    $tray = $this->getJson('/api/v1/aul/admin/forums/moderation', $this->h)->json('data.reported');
    expect($tray)->toHaveCount(1)->and($tray[0]['reports'])->toHaveCount(2)->and(json_encode($tray[0]['reports']))->not->toContain('Foro Aula');

    // El dato personal se retira del texto y no queda en la bitácora; el mensaje vuelve a verse al aprobarlo.
    $this->postJson("/api/v1/aul/forums/posts/{$p}/redact", ['fragment' => '99999999', 'reason' => 'Dato de tercero'], $this->h)->assertStatus(422);
    $this->postJson("/api/v1/aul/forums/posts/{$p}/redact", ['fragment' => '12345678', 'reason' => 'DNI 12345678'], $this->h)->assertStatus(422);
    $this->postJson("/api/v1/aul/forums/posts/{$p}/redact", ['fragment' => '12345678', 'reason' => 'Dato de tercero'], $this->h)->assertOk();
    $this->postJson("/api/v1/aul/forums/posts/{$p}/moderate", ['decision' => 'approve'], $this->h)->assertOk();
    expect($this->getJson("/api/v1/aul/forums/threads/{$t}", $b)->assertOk()->json('data.posts.0.body'))->toBe('El DNI de Juan es [dato personal retirado]')
        ->and(forumDb(fn () => DB::selectOne("select count(*) as n from audit_logs where entity_id = ? and changes::text like '%12345678%'", [$p])->n))->toBe(0)
        ->and(forumNotices('aul.forum_moderated', $aUser))->toHaveCount(1);
    expect(fn () => forumDb(fn () => DB::transaction(fn () => DB::update('update forum_reports set detail = null'))))->toThrow(Exception::class);   // inalterable
});

it('avisa la consulta sin responder al vencer su plazo y lo descuenta del indicador', function () {
    [, $worker, $wid] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    [$tUser, $trainer] = forumTrainer($this, ESENCIAL_EMAIL);
    forumEnroll($this, $wid);
    $f = forumNew($this, ['answer_sla_hours' => 24]);
    $late = $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Sin respuesta', 'body' => 'x'], $worker)->assertCreated()->json('data.id');
    $ok = $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Con respuesta', 'body' => 'x'], $worker)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/aul/forums/threads/{$ok}/posts", ['body' => 'Sí'], $trainer)->assertCreated();
    $kpi = fn (string $code) => forumDb(fn () => (new KpiService)->overview((int) date('Y'), null, null, [$code])[0]);
    expect((float) $kpi('aul_forum_answer_sla')['value'])->toBe(100.0);   // la que sigue en plazo no se juzga

    forumDb(fn () => DB::update("update forum_threads set created_at = now() - interval '25 hours' where id = ?", [$late]));
    $run = fn (?bool $digest = false) => forumDb(fn () => app(AulAlerts::class)->forCompany(DB::connection(), HUAYLAS_ID, $digest));
    $run();
    $run();
    expect(forumNotices('aul.forum_unanswered', $tUser))->toHaveCount(1);
    $k = $kpi('aul_forum_answer_sla');
    expect((float) $k['value'])->toBe(50.0)->and((int) $k['denominator'])->toBe(2);

    $r = collect($this->getJson('/api/v1/aul/admin/reports/forums', $this->h)->assertOk()->json('data.courses'))->firstWhere('course_id', $this->course);
    expect($r['questions'])->toBe(2)->and($r['in_sla'])->toBe(1)->and($r['participants'])->toBe(1)->and((float) $r['participation_pct'])->toBe(100.0);
    $this->get('/api/v1/aul/admin/reports/forums.xlsx', $this->h)->assertOk();
    $this->getJson('/api/v1/aul/admin/reports/forums', $worker)->assertStatus(403);
});

it('la suscripción manda: silenciado no avisa y el resumen diario sale una vez', function () {
    [$wUser, $worker, $wid] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    [, $trainer] = forumTrainer($this, ESENCIAL_EMAIL);
    forumEnroll($this, $wid);
    $f = forumNew($this, ['forum_type' => 'announcements', 'who_can_post' => 'trainers_only']);
    $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Yo no abro temas', 'body' => 'x'], $worker)->assertStatus(409);
    $this->putJson("/api/v1/aul/forums/{$f}/subscription", ['frequency' => 'instant', 'muted' => true], $worker)->assertOk()->assertJsonPath('data.muted', true);
    $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Cambio de fecha', 'body' => 'x'], $trainer)->assertCreated();
    expect(forumNotices('aul.forum_reply', $wUser))->toBe([]);

    $this->putJson("/api/v1/aul/forums/{$f}/subscription", ['frequency' => 'daily'], $worker)->assertOk();
    foreach ([1, 2] as $i) {
        forumDb(fn () => app(AulAlerts::class)->forCompany(DB::connection(), HUAYLAS_ID, true));
    }
    expect(forumNotices('aul.forum_digest', $wUser))->toHaveCount(1)->and(forumNotices('aul.forum_digest', $wUser)[0]->body)->toContain('1 mensaje nuevo');
});

it('el adjunto solo lo abre quien lee el mensaje y respeta el foro', function () {
    [, $a, $wa] = forumMember($this, PROFESIONAL_EMAIL, 'worker');
    [, $b, $wb] = forumMember($this, ESENCIAL_EMAIL, 'worker');
    forumEnroll($this, $wa);
    $file = fn () => $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('arnes.png'), 'module' => 'AUL'], $a + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $f = forumNew($this);
    $id = $file();
    $t = $this->postJson("/api/v1/aul/forums/{$f}/threads", ['title' => 'Mi arnés', 'body' => 'Mira', 'attachment_file_id' => $id], $a)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/aul/forums/threads/{$t}/posts", ['body' => 'Otra vez', 'attachment_file_id' => $id], $a)->assertStatus(422);   // un archivo, un mensaje
    $this->getJson("/api/v1/files/{$id}", $b)->assertStatus(403);
    forumDb(fn () => DB::insert("insert into course_enrollments (company_id, course_id, worker_id, source, status, enrolled_at) values (?, ?, ?, 'manual', 'enrolled', now())", [HUAYLAS_ID, $this->course, $wb]));
    $this->get("/api/v1/files/{$id}", $b)->assertOk();
    $no = forumNew($this, ['title' => 'Sin adjuntos', 'allow_attachments' => false]);
    $this->postJson("/api/v1/aul/forums/{$no}/threads", ['title' => 'Mi arnés', 'body' => 'Mira', 'attachment_file_id' => $file()], $a)->assertStatus(422);
});

it('el foro sigue a su curso: versión nueva con su configuración y archivo al archivarse', function () {
    $l = $this->postJson("/api/v1/aul/admin/courses/{$this->course}/lessons", ['lesson_type' => 'forum', 'title' => 'Participa', 'min_posts' => 3, 'min_replies' => 1], $this->h)->assertCreated()->json('data.id');
    $f = $this->getJson("/api/v1/aul/admin/forums?course_id={$this->course}", $this->h)->json('data.0.id');
    $this->deleteJson("/api/v1/aul/admin/forums/{$f}", [], $this->h)->assertStatus(409);   // es una lección
    $this->postJson("/api/v1/aul/admin/forums/{$f}/status", ['status' => 'closed'], $this->h)->assertOk();
    $this->postJson("/api/v1/aul/admin/courses/{$this->course}/publish", ['publish' => true], $this->h)->assertStatus(422);
    $this->postJson("/api/v1/aul/admin/forums/{$f}/status", ['status' => 'open'], $this->h)->assertOk();
    $this->postJson("/api/v1/aul/admin/courses/{$this->course}/publish", ['publish' => true], $this->h)->assertOk();
    $v2 = $this->postJson("/api/v1/aul/admin/courses/{$this->course}/new-version", [], $this->h)->assertCreated()->json('data.id');
    $copy = $this->getJson("/api/v1/aul/admin/forums?course_id={$v2}", $this->h)->json('data.0');
    expect($copy['min_posts_for_completion'])->toBe(3)->and($copy['lesson_id'])->not->toBeNull()->not->toBe($l)->and($copy['threads_count'])->toBe(0);
    $this->postJson("/api/v1/aul/admin/courses/{$v2}/publish", ['publish' => true], $this->h)->assertOk();
    expect($this->getJson("/api/v1/aul/admin/forums?course_id={$this->course}", $this->h)->json('data.0.status'))->toBe('archived');
});

it('los ajustes de la empresa mandan sobre el valor general', function () {
    $this->putJson('/api/v1/company-settings/aul.forum_moderation_default', ['value' => 'otra'], $this->h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/aul.forum_moderation_default', ['value' => 'before'], $this->h)->assertOk()->assertJsonPath('data.value', 'before');
    $this->putJson('/api/v1/company-settings/aul.forum_default_on_new_course', ['value' => true], $this->h)->assertOk();
    $c = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Nace con foro', 'hours' => 1, 'category' => 'Alto riesgo'], $this->h)->assertCreated()->json('data.id');
    $f = $this->getJson("/api/v1/aul/admin/forums?course_id={$c}", $this->h)->json('data');
    expect($f)->toHaveCount(1)->and($f[0]['moderation'])->toBe('before')->and($f[0]['title'])->toBe('Consultas del curso');
    $s = collect($this->getJson('/api/v1/company-settings/AUL', $this->h)->assertOk()->json('data'))->keyBy('key');
    expect($s['aul.forum_moderation_default']['general'])->toBe('after')->and($s['aul.forum_moderation_default']['options'])->toHaveCount(3)->and($s['aul.forum_answer_sla_hours']['general'])->toBe(48);
});
