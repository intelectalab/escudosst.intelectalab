<?php

// Aula virtual (M-AUL): panel con indicadores (SCR-AUL-01), libro de calificaciones en Excel (SCR-AUL-06), matrícula por
// Excel (SCR-AUL-05), «Mi disponibilidad» (SCR-AUL-12), «Mis cursos» del capacitador con rezagados y mensajes
// (SCR-AUL-13), recomendar oferta o a empresa compradora con avisos de consentimiento (SCR-AUL-16), editar mensaje y
// aprobar en lote (SCR-AUL-17), perfil similar por cargo declarado (RN-AUL-24) y asistencia en CAP (RN-AUL-18).

use App\Core\Auth\Permissions;
use App\Core\Support\Xlsx;
use App\Modules\AUL\Progress;
use App\Modules\AUL\RecommendationDelivery;
use App\Modules\TRB\SheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function aulwkH(): array
{
    return authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
}

/** Curso publicado con una lectura obligatoria. */
function aulwkCourse($t, array $h, string $title = 'Curso'): string
{
    $c = $t->postJson('/api/v1/aul/admin/courses', ['title' => $title.' '.uniqid(), 'hours' => 2, 'category' => 'Alto riesgo'], $h)->assertCreated()->json('data.id');
    $t->postJson("/api/v1/aul/admin/courses/{$c}/lessons", ['lesson_type' => 'text', 'title' => 'Lectura', 'content_html' => '<p>Hola</p>'], $h)->assertCreated();
    $t->postJson("/api/v1/aul/admin/courses/{$c}/publish", ['publish' => true], $h)->assertOk();

    return $c;
}

function aulwkWorker($t, array $h, string $name, ?string $doc = null): array
{
    $doc ??= (string) random_int(40000000, 79999999);
    $id = $t->postJson('/api/v1/records/TRB/workers', ['document_number' => $doc, 'first_name' => $name, 'paternal_last_name' => 'Aula'], $h)->assertCreated()->json('data.id');

    return [$id, $doc];
}

function aulwkTrainer(string $course, array $perms = []): array
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
    $role = DB::selectOne("select id from roles where account_id is null and code = 'trainer'")->id;
    if (! DB::selectOne('select 1 as ok from memberships where company_id = ? and user_id = ? and deleted_at is null', [HUAYLAS_ID, $uid])) {
        DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    }
    $cols = array_keys($perms);
    DB::insert('insert into trainer_permissions (company_id, trainer_user_id, course_id'.($cols ? ', '.implode(', ', $cols) : '').') values (?, ?, ?'.str_repeat(', ?', count($cols)).')',
        [HUAYLAS_ID, $uid, $course, ...array_map(fn ($v) => $v ? 'true' : 'false', array_values($perms))]);
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();

    return [$uid, authHeaders(tokenFor(PROFESIONAL_EMAIL), HUAYLAS_ID)];
}

function aulwkLearner(string $name, bool $consent, ?string $jobTitle = null): string
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);

    return DB::selectOne("insert into external_learners (company_id, document_type, document_number, document_number_hash, document_last4, first_name, last_name, email, data_consent_at,
                                consent_text_version, marketing_consent, marketing_consent_at, source, status, job_title)
                          values (?, 'DNI', 'x', decode(md5(random()::text), 'hex'), '0000', ?, 'Externo', ?, now(), 'v1', ?, case when ? then now() end, 'manual', 'active', ?) returning id",
        [HUAYLAS_ID, $name, strtolower($name).uniqid().'@externo.test', $consent ? 'true' : 'false', $consent ? 'true' : 'false', $jobTitle])->id;
}

function aulwkSheet(string $content): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'aulwk').'.xlsx';
    file_put_contents($tmp, $content);
    $rows = SheetReader::read($tmp, 'libro.xlsx');
    @unlink($tmp);

    return array_values($rows);
}

it('el panel muestra avance promedio, desaprobados, permanencia por área y cargo y cursos por vencer', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Panel');
    [$a] = aulwkWorker($this, $h, 'Ana');
    [$b] = aulwkWorker($this, $h, 'Beto');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => [$a, $b], 'due_on' => now('America/Lima')->addDays(2)->toDateString()], $h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update course_enrollments set progress_pct = 50, active_seconds_total = 1200, status = 'in_progress' where course_id = ? and worker_id = ?", [$c, $a]);
    DB::update("update course_enrollments set status = 'failed', progress_pct = 100, active_seconds_total = 600 where course_id = ? and worker_id = ?", [$c, $b]);

    $d = $this->getJson('/api/v1/aul/admin/overview', $h)->assertOk()->json('data');
    $card = collect($d['courses'])->firstWhere('id', $c);
    expect($card['failed'])->toBe(1)->and($card['avg_progress'])->toBe(75)->and($card['avg_active_seconds'])->toBe(900)
        ->and($d['kpis']['failed'])->toBeGreaterThanOrEqual(1)->and($d['kpis'])->toHaveKeys(['avg_progress', 'avg_active_seconds', 'due_soon'])
        ->and(collect($d['due_soon'])->firstWhere('id', $c)['pending'])->toBe(1)   // el desaprobado ya no cuenta
        ->and($d['time_by'])->toHaveKeys(['area', 'position']);
});

it('exporta el libro de calificaciones del curso a Excel', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Libro');
    [$a] = aulwkWorker($this, $h, 'Carla');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => [$a]], $h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update course_enrollments set final_score = 85, final_score_label = 'A', passed = true where course_id = ?", [$c]);

    $r = $this->get("/api/v1/aul/admin/courses/{$c}/grades.xlsx", $h)->assertOk();
    expect($r->headers->get('content-type'))->toContain('spreadsheetml');
    $rows = aulwkSheet($r->getContent());
    expect($rows[0][0])->toContain('Libro de calificaciones')->and($rows[2])->toContain('Nota final (%)')
        ->and(collect($rows)->first(fn ($x) => str_contains($x[0] ?? '', 'Carla')))->toContain('A')->toContain('Sí');
});

it('matricula importando un Excel: revisa fila por fila y no duplica', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Import');
    [$a, $docA] = aulwkWorker($this, $h, 'Dora');
    [$b, $docB] = aulwkWorker($this, $h, 'Eloy');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => [$b]], $h)->assertCreated();

    $this->get("/api/v1/aul/admin/courses/{$c}/participants/import/template", $h)->assertOk();
    $head = ['Tipo de documento', 'Número de documento', 'Fecha límite'];
    $make = fn (array $rows) => UploadedFile::fake()->createWithContent('matricula.xlsx',
        Xlsx::build('Participantes', [['EscudoSST · Plantilla de matrícula del aula · versión AUL-P1'], ['i'], ['i'], ['Curso'], $head, ...$rows], 5));
    $rows = [['DNI', $docA, now()->addDays(10)->format('d/m/Y')], ['', $docB, ''], ['DNI', '99999998', ''], ['Licencia', '123', ''], ['DNI', $docA, '']];

    $p = $this->post("/api/v1/aul/admin/courses/{$c}/participants/import/preview", ['file' => $make($rows)], $h)->assertOk()->json('data');
    expect($p['valid'])->toBe(1)->and($p['already'])->toBe(1)->and($p['with_errors'])->toBe(3)
        ->and($p['rows'][2]['errors'][0])->toContain('No hay un trabajador')
        ->and($p['rows'][0]['document'])->toBe('DNI ****'.substr($docA, -4))->and(json_encode($p))->not->toContain($docA);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select count(*) as n from course_enrollments where course_id = ? and worker_id = ?', [$c, $a])->n)->toBe(0);   // la revisión no guarda

    $i = $this->post("/api/v1/aul/admin/courses/{$c}/participants/import", ['file' => $make($rows)], $h)->assertOk()->json('data');
    expect($i['enrolled'])->toBe(1)->and($i['already'])->toBe(1)->and($i['failed'])->toBe(3);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $e = DB::selectOne('select due_on, source from course_enrollments where course_id = ? and worker_id = ?', [$c, $a]);
    expect($e->due_on)->toBe(now()->addDays(10)->toDateString());
    // Repetir no duplica.
    expect($this->post("/api/v1/aul/admin/courses/{$c}/participants/import", ['file' => $make($rows)], $h)->assertOk()->json('data.enrolled'))->toBe(0);

    // Plantilla de otra versión: se rechaza.
    $old = UploadedFile::fake()->createWithContent('m.xlsx', Xlsx::build('P', [['Plantilla vieja'], $head, ['DNI', $docA, '']], 2));
    $this->post("/api/v1/aul/admin/courses/{$c}/participants/import/preview", ['file' => $old], $h)->assertStatus(422);

    // El capacitador sin «matricular» no importa.
    [, $th] = aulwkTrainer($c, ['can_grade' => true]);
    $this->post("/api/v1/aul/admin/courses/{$c}/participants/import/preview", ['file' => $make($rows)], $th)->assertForbidden();
});

it('el capacitador registra y quita su propia disponibilidad semanal', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Dispo');
    [$uid, $th] = aulwkTrainer($c);
    $this->postJson('/api/v1/aul/admin/trainers/availability', ['trainer_user_id' => $uid, 'weekday' => 2, 'start_time' => '09:00', 'end_time' => '11:00', 'modality' => 'virtual',
        'date_from' => now()->toDateString()], $th)->assertCreated();
    $this->postJson('/api/v1/aul/admin/trainers/availability', ['trainer_user_id' => $uid, 'weekday' => 2, 'start_time' => '10:00', 'end_time' => '12:00', 'modality' => 'in_person'], $th)->assertStatus(422);
    $me = (string) DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $this->postJson('/api/v1/aul/admin/trainers/availability', ['trainer_user_id' => $me, 'weekday' => 3, 'start_time' => '09:00', 'end_time' => '10:00', 'modality' => 'virtual'], $th)->assertForbidden();

    $mine = $this->getJson('/api/v1/aul/admin/my/availability', $th)->assertOk()->json('data');
    expect($mine['slots'])->toHaveCount(1)->and($mine['slots'][0]['start_time'])->toBe('09:00')->and($mine['slots'][0]['date_from'])->toBe(now()->toDateString());

    // No quita franjas de otro capacitador.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $other = DB::selectOne("insert into trainer_availability (company_id, trainer_user_id, kind, weekday, start_time, end_time, modality) values (?, ?, 'weekly', 4, '08:00', '09:00', 'virtual') returning id",
        [HUAYLAS_ID, $me])->id;
    $this->deleteJson("/api/v1/aul/admin/my/availability/{$other}", [], $th)->assertNotFound();
    $this->deleteJson("/api/v1/aul/admin/my/availability/{$mine['slots'][0]['id']}", [], $th)->assertOk();
    expect($this->getJson('/api/v1/aul/admin/my/availability', $th)->json('data.slots'))->toBe([]);
});

it('«Mis cursos» del capacitador lista rezagados y envía mensajes solo con el permiso', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Rezagos');
    $otro = aulwkCourse($this, $h, 'Ajeno');
    [$a] = aulwkWorker($this, $h, 'Fito');
    [$b] = aulwkWorker($this, $h, 'Gaby');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => [$a, $b]], $h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update course_enrollments set enrolled_at = now() - interval '30 days', last_activity_at = now() - interval '20 days', status = 'in_progress' where course_id = ? and worker_id = ?", [$c, $a]);

    [, $th] = aulwkTrainer($c);
    $d = $this->getJson('/api/v1/aul/admin/my/courses', $th)->assertOk()->json('data');
    expect(collect($d['courses'])->pluck('id')->all())->toBe([$c]);   // solo sus cursos (RN-AUL-03)
    $mine = $d['courses'][0];
    expect($mine['can_message'])->toBeFalse()->and($mine['lagging'])->toHaveCount(1)->and($mine['lagging'][0]['name'])->toContain('Fito')
        ->and($mine['lagging'][0]['idle_days'])->toBeGreaterThanOrEqual(19);

    $this->postJson("/api/v1/aul/admin/courses/{$c}/messages", ['body' => 'Retoma el curso'], $th)->assertForbidden();
    $this->postJson("/api/v1/aul/admin/courses/{$otro}/messages", ['body' => 'Hola'], $th)->assertNotFound();
    DB::update('update trainer_permissions set can_message_participants = true where course_id = ?', [$c]);
    expect($this->getJson('/api/v1/aul/admin/my/courses', $th)->json('data.courses.0.can_message'))->toBeTrue();
    $s = $this->postJson("/api/v1/aul/admin/courses/{$c}/messages", ['body' => 'Retoma el curso esta semana', 'enrollment_ids' => [$mine['lagging'][0]['enrollment_id']]], $th)->assertCreated()->json('data');
    expect($s['sent'])->toBe(1);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $n = DB::selectOne("select recipient_worker_id, body, title from notifications where event_code = 'aul.trainer_message' and subject_id = ?", [$mine['lagging'][0]['enrollment_id']]);
    expect($n->recipient_worker_id)->toBe($a)->and($n->body)->toBe('Retoma el curso esta semana')->and($n->title)->toContain('Rezagos');
    $hist = $this->getJson("/api/v1/aul/admin/courses/{$c}/messages", $th)->assertOk()->json('data');
    expect($hist[0]['body'])->toBe('Retoma el curso esta semana')->and($hist[0]['recipients'])->toBe(1);
    // A todos los participantes del curso.
    expect($this->postJson("/api/v1/aul/admin/courses/{$c}/messages", ['body' => 'Aviso general'], $h)->assertCreated()->json('data.sent'))->toBe(2);
});

it('«Mis cursos» muestra la aprobación al primer intento, quién no empezó y se exporta a Excel', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Tablero');
    $ajeno = aulwkCourse($this, $h, 'De otro');
    $w = array_map(fn ($n) => aulwkWorker($this, $h, $n)[0], ['Ana', 'Beto', 'Caro', 'Dino']);
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => $w], $h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $set = fn (int $i, string $sql) => DB::selectOne("update course_enrollments set {$sql} where course_id = ? and worker_id = ? returning id", [$c, $w[$i]])->id;
    $e = [$set(0, "status = 'completed', started_at = now(), completed_at = now(), progress_pct = 100, active_seconds_total = 7200, last_activity_at = now()"),
        $set(1, "status = 'failed', started_at = now(), progress_pct = 50, last_activity_at = now()"), $set(2, "enrolled_at = now() - interval '4 days'"), $set(3, "status = 'in_progress', started_at = now(), last_activity_at = now() - interval '4 days'")];
    $l = DB::selectOne('select id from course_lessons where course_id = ? limit 1', [$c])?->id;
    foreach ([[0, 1, 'true'], [1, 1, 'false'], [1, 2, 'true'], [3, 1, 'false']] as [$i, $n, $ok]) {
        DB::insert("insert into quiz_attempts (company_id, enrollment_id, lesson_id, attempt_number, score, max_score, passed, status, submitted_at) values (?, ?, ?, ?, 10, 20, ?, 'graded', now())", [HUAYLAS_ID, $e[$i], $l, $n, $ok]);
    }
    $this->putJson('/api/v1/company-settings/aul.enrollment_start_deadline_days', ['value' => 3], $h)->assertOk();

    [, $th] = aulwkTrainer($c);
    $m = $this->getJson('/api/v1/aul/admin/my/courses', $th)->assertOk()->json('data.courses');
    expect($m)->toHaveCount(1)->and($m[0])->toMatchArray(['enrolled' => 4, 'avg_progress' => 37.5, 'passed' => 1, 'not_started' => 1, 'avg_active_seconds' => 1800])
        ->and($m[0]['pass_rate'])->toEqual(50)->and($m[0]['first_attempt_pass_rate'])->toEqual(33.3)
        // Solo quien no empezó pasó su plazo (3 días); quien ya empezó tiene el suyo (7).
        ->and($m[0]['lagging'])->toHaveCount(1)->and($m[0]['lagging'][0]['name'])->toContain('Caro')->and($m[0]['lagging'][0]['not_started'])->toBeTrue();

    $rows = json_encode(aulwkSheet($this->get('/api/v1/aul/admin/my/courses.xlsx', $th)->assertOk()->getContent()), JSON_UNESCAPED_UNICODE);
    expect($rows)->toContain('Ana')->toContain('TODO EL CURSO')->toContain('33.3')->not->toContain('De otro');
});

it('recomienda una oferta a un participante externo o a una empresa compradora y avisa de quién no tiene consentimiento', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Oferta');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $offer = DB::selectOne("insert into course_offers (company_id, course_id, slug, title, list_price, is_public, status) values (?, ?, ?, 'Oferta altura', 100, true, 'published') returning id",
        [HUAYLAS_ID, $c, 'of-'.random_int(1000, 99999)])->id;
    $sin = aulwkLearner('Hugo', false);
    $con = aulwkLearner('Inés', true);
    $ruc = '20'.random_int(100000000, 999999999);
    DB::update('update external_learners set buyer_company_ruc = ?, buyer_company_name = ? where id = ?', [$ruc, 'Constructora Prueba SAC', $sin]);

    $t = $this->getJson('/api/v1/aul/admin/recommendations/targets', $h)->assertOk()->json('data');
    expect(collect($t['offers'])->pluck('id'))->toContain($offer)->and(collect($t['buyers'])->pluck('ruc'))->toContain($ruc);

    $p = $this->postJson('/api/v1/aul/admin/recommendations/preview', ['course_offer_id' => $offer, 'target_scope' => 'learner', 'external_learner_id' => $sin, 'channel' => 'email'], $h)->assertOk()->json('data');
    expect($p['to_create'])->toBe(1)->and($p['no_consent'])->toBe(['Hugo Externo']);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select count(*) as n from course_recommendations where external_learner_id = ?', [$sin])->n)->toBe(0);   // la vista previa no guarda

    $r = $this->postJson('/api/v1/aul/admin/recommendations/external', ['course_offer_id' => $offer, 'target_scope' => 'learner', 'external_learner_id' => $sin, 'channel' => 'email', 'message' => 'Te sirve'], $h)
        ->assertCreated()->json('data');
    expect($r['created'])->toBe(1)->and($r['no_consent'])->toBe(['Hugo Externo']);
    $this->postJson('/api/v1/aul/admin/recommendations/external', ['course_id' => $c, 'target_scope' => 'learner', 'external_learner_id' => $con, 'channel' => 'email'], $h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $rows = collect(DB::select('select external_learner_id, channel, course_offer_id, status, message from course_recommendations where course_id = ? and external_learner_id is not null', [$c]))->keyBy('external_learner_id');
    expect($rows[$sin]->channel)->toBe('in_app')->and($rows[$sin]->course_offer_id)->toBe($offer)->and($rows[$sin]->status)->toBe('sent')
        ->and($rows[$con]->channel)->toBe('email');
    // Sin repetir.
    expect($this->postJson('/api/v1/aul/admin/recommendations/external', ['course_id' => $c, 'target_scope' => 'learner', 'external_learner_id' => $con], $h)->json('data.duplicated'))->toBe(['Inés Externo']);

    // Empresa compradora: una recomendación para la empresa; su participante sin consentimiento → solo portal.
    $b = $this->postJson('/api/v1/aul/admin/recommendations/external', ['course_id' => $c, 'target_scope' => 'buyer_company', 'buyer_company_ruc' => $ruc, 'channel' => 'whatsapp'], $h)->assertCreated()->json('data');
    expect($b['created'])->toBe(1)->and($b['no_consent'])->toBe(['Constructora Prueba SAC']);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $br = DB::selectOne('select target_scope, channel, buyer_company_name from course_recommendations where buyer_company_ruc = ?', [$ruc]);
    expect($br->target_scope)->toBe('buyer_company')->and($br->channel)->toBe('in_app')->and($br->buyer_company_name)->toBe('Constructora Prueba SAC');

    // Trabajadores: la vista previa avisa de quien ya está matriculado.
    [$w] = aulwkWorker($this, $h, 'Iván');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => [$w]], $h)->assertCreated();
    $wp = $this->postJson('/api/v1/aul/admin/recommendations/preview', ['course_id' => $c, 'target_scope' => 'person', 'worker_id' => $w], $h)->assertOk()->json('data');
    expect($wp['enrolled'])->toBe(['Iván Aula'])->and($wp['to_create'])->toBe(0);
});

it('edita el mensaje de una sugerida y aprueba en lote', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Bandeja');
    [$a] = aulwkWorker($this, $h, 'Juan');
    [$b] = aulwkWorker($this, $h, 'Kati');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $rule = DB::selectOne("insert into recommendation_rules (company_id, code, name, rule_type, audience, channels, is_active) values (?, ?, 'Regla', 'matrix_gap', 'workers', '{in_app}', false) returning id",
        [HUAYLAS_ID, 'RB-'.random_int(100, 999)])->id;
    $ids = [];
    foreach ([$a, $b] as $w) {
        $ids[] = DB::selectOne("insert into course_recommendations (company_id, course_id, worker_id, rule_id, source, target_scope, reason_code, message, channel, status, dedupe_key)
                                values (?, ?, ?, ?, 'rule', 'person', 'matrix_gap', 'Original', 'in_app', 'suggested', ?) returning id", [HUAYLAS_ID, $c, $w, $rule, 'rb:'.$w])->id;
    }
    $this->putJson("/api/v1/aul/admin/recommendations/{$ids[0]}/message", ['message' => 'Tu puesto lo requiere este mes'], $h)->assertOk();
    $this->putJson("/api/v1/aul/admin/recommendations/{$ids[0]}/message", ['message' => ''], $h)->assertStatus(422);

    $r = $this->postJson('/api/v1/aul/admin/recommendations/approve', ['ids' => $ids], $h)->assertOk()->json('data');
    expect($r['approved'])->toBe(2)->and($r['skipped'])->toBe([]);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $rows = collect(DB::select('select id, status, message, sent_at from course_recommendations where id = any(?::uuid[])', ['{'.implode(',', $ids).'}']))->keyBy('id');
    // M-AUL §9: quedan «aprobadas» (sin enviar todavía); no se vuelven a aprobar y su mensaje aún se corrige.
    expect($rows[$ids[0]]->status)->toBe('approved')->and($rows[$ids[0]]->message)->toBe('Tu puesto lo requiere este mes')->and($rows[$ids[1]]->sent_at)->toBeNull();
    expect($this->postJson('/api/v1/aul/admin/recommendations/approve', ['ids' => [$ids[0]]], $h)->json('data.skipped.0.reason'))->toContain('ya se aprobó');
    $this->putJson("/api/v1/aul/admin/recommendations/{$ids[0]}/message", ['message' => 'Tu puesto lo exige este mes'], $h)->assertOk();
    // El envío las publica en el portal («enviadas») y avisa al trabajador; ya enviadas, el mensaje no cambia.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    app(RecommendationDelivery::class)->forCompany(DB::connection(), HUAYLAS_ID);
    $rows = collect(DB::select('select id, status, message, sent_at from course_recommendations where id = any(?::uuid[])', ['{'.implode(',', $ids).'}']))->keyBy('id');
    expect($rows[$ids[0]]->status)->toBe('sent')->and($rows[$ids[0]]->message)->toBe('Tu puesto lo exige este mes')->and($rows[$ids[1]]->sent_at)->not->toBeNull()
        ->and(DB::selectOne("select count(*) as n from notifications where event_code = 'aul.course_recommended' and subject_id = any(?::uuid[])", ['{'.implode(',', $ids).'}'])->n)->toBe(2);
    DB::select("select set_config('app.company_id', '', false)");
    $this->putJson("/api/v1/aul/admin/recommendations/{$ids[0]}/message", ['message' => 'Otro'], $h)->assertStatus(409);
});

it('el perfil similar recomienda por cargo declarado del participante externo (RN-AUL-24)', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Perfil');
    $took = aulwkLearner('Luz', false, 'Supervisor de obra');
    $same = aulwkLearner('Mario', false, '  supervisor   de OBRA ');
    $other = aulwkLearner('Nora', false, 'Contadora');
    $blank = aulwkLearner('Omar', false, null);
    DB::insert("insert into course_enrollments (company_id, course_id, external_learner_id, source, status) values (?, ?, ?, 'manual', 'in_progress')", [HUAYLAS_ID, $c, $took]);

    $rule = $this->postJson('/api/v1/aul/admin/rules', ['code' => 'R-PERF', 'name' => 'Perfil', 'rule_type' => 'similar_buyers', 'audience' => 'external_learners', 'channels' => ['in_app'],
        'course_ids' => [$c], 'parameters' => ['match_by' => ['position']]], $h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/aul/admin/rules', ['code' => 'R-MAL', 'name' => 'Mal', 'rule_type' => 'similar_buyers', 'audience' => 'external_learners', 'channels' => ['in_app'],
        'course_ids' => [$c], 'parameters' => ['match_by' => ['rubro']]], $h)->assertStatus(422);
    $run = $this->postJson("/api/v1/aul/admin/rules/{$rule}/run", ['dry_run' => false], $h)->assertOk()->json('data');
    expect($run['created'])->toBe(1);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $to = array_column(DB::select('select external_learner_id, message from course_recommendations where rule_id = ?', [$rule]), 'message', 'external_learner_id');
    expect(array_keys($to))->toBe([$same])->and($to[$same])->toContain('Participantes con tu perfil también tomaron')
        ->and($to)->not->toHaveKey($other)->and($to)->not->toHaveKey($blank)->and($to)->not->toHaveKey($took);
});

it('al completar una matrícula crea una sola asistencia acreditada en CAP (RN-AUL-18)', function () {
    $h = aulwkH();
    $c = aulwkCourse($this, $h, 'Asistencia');
    [$w] = aulwkWorker($this, $h, 'Pía');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/enroll", ['worker_ids' => [$w]], $h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $training = DB::selectOne("insert into trainings (company_id, title, training_type, modality, course_id, status) values (?, 'Tema del aula', 'specific', 'virtual', ?, 'scheduled') returning id", [HUAYLAS_ID, $c])->id;
    $e = DB::selectOne('select * from course_enrollments where course_id = ? and worker_id = ?', [$c, $w]);
    $lesson = DB::selectOne('select id from course_lessons where course_id = ?', [$c])->id;
    Progress::mark($e, $lesson, ['done' => true]);
    Progress::mark($e, $lesson, ['done' => true]);   // el evento llega dos veces

    $att = DB::select('select a.hours, a.check_in_method, s.training_id from training_attendances a join training_sessions s on s.id = a.session_id where a.worker_id = ? and a.deleted_at is null', [$w]);
    expect($att)->toHaveCount(1)->and($att[0]->training_id)->toBe($training)->and((float) $att[0]->hours)->toBe(2.0)->and($att[0]->check_in_method)->toBe('virtual')
        ->and(DB::selectOne("select count(*) as n from training_certificates where course_enrollment_id = ? and status <> 'voided'", [$e->id])->n)->toBe(1);
});

it('la regla de recomendación sigue la ficha: borrador → activa ↔ en pausa → archivada, y la archivada no cambia (M-AUL §9)', function () {
    $h = aulwkH();
    $body = ['code' => 'R-ST', 'name' => 'Estados', 'rule_type' => 'certificate_expiring', 'audience' => 'workers', 'channels' => ['in_app']];
    $this->postJson('/api/v1/aul/admin/rules', $body, $h)->assertStatus(201);
    $rule = DB::selectOne("select id, status, is_active from recommendation_rules where code = 'R-ST'");
    expect([$rule->status, $rule->is_active])->toBe(['draft', false]);
    $st = fn () => DB::selectOne('select status, is_active from recommendation_rules where id = ?', [$rule->id]);

    // Borrador no pasa a pausa.
    $this->patchJson("/api/v1/records/AUL/recommendation_rules/{$rule->id}", ['status' => 'paused'], $h)->assertStatus(422)->assertJsonValidationErrors('status');
    $this->patchJson("/api/v1/records/AUL/recommendation_rules/{$rule->id}", ['is_active' => true], $h)->assertOk();
    expect((array) $st())->toBe(['status' => 'active', 'is_active' => true]);
    $this->patchJson("/api/v1/records/AUL/recommendation_rules/{$rule->id}", ['is_active' => false], $h)->assertOk();
    expect((array) $st())->toBe(['status' => 'paused', 'is_active' => false]);
    $this->patchJson("/api/v1/records/AUL/recommendation_rules/{$rule->id}", ['status' => 'archived'], $h)->assertOk();
    expect((array) $st())->toBe(['status' => 'archived', 'is_active' => false]);
    $this->patchJson("/api/v1/records/AUL/recommendation_rules/{$rule->id}", ['is_active' => true], $h)->assertStatus(409);
    $this->putJson("/api/v1/aul/admin/rules/{$rule->id}", $body + ['is_active' => true], $h)->assertStatus(409);
});
