<?php

// Inicio propio de quien no ve el tablero (GET /dsh/home/mine) y del trabajador (/me/worker): contratista, capacitador y
// participante externo reciben solo lo suyo; lo que se dice de «puede entrar» coincide con lo que revisa la garita.

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

function phInHuaylas(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function phDay(int $days): string
{
    return now('America/Lima')->addDays($days)->toDateString();
}

function phUser(): string
{
    return DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
}

/** Da a la persona de prueba el rol en Huaylas (con su contratista o su ficha de trabajador, si toca) y devuelve sus cabeceras. */
function phMember(string $role, ?string $contractor = null, ?string $worker = null): array
{
    phInHuaylas(function () use ($role, $contractor, $worker) {
        $boss = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
        $rid = DB::selectOne('select id from roles where account_id is null and code = ?', [$role])->id;
        $m = DB::selectOne("insert into memberships (company_id, user_id, role_id, status, accepted_at, invited_by, worker_id) values (?, ?, ?, 'active', now(), ?, ?) returning id", [HUAYLAS_ID, phUser(), $rid, $boss, $worker])->id;
        if ($contractor) {
            DB::insert("insert into membership_scopes (company_id, membership_id, scope_type, contractor_id) values (?, ?, 'contractor', ?)", [HUAYLAS_ID, $m, $contractor]);
        }
    });
    app('auth')->forgetGuards();
    Permissions::flush();
    app()->forgetInstance(CompanyContext::class);

    return authHeaders(tokenFor(PROFESIONAL_EMAIL), HUAYLAS_ID);
}

function phContractor(string $ruc, string $name): string
{
    return phInHuaylas(fn () => DB::selectOne("insert into contractors (company_id, ruc, legal_name, status) values (?, ?, ?, 'active') returning id", [HUAYLAS_ID, $ruc, $name])->id);
}

function phCrew(string $contractor, string $name, ?string $type): string
{
    return phInHuaylas(function () use ($contractor, $name, $type) {
        $id = DB::selectOne("insert into contractor_workers (company_id, contractor_id, document_type, document_number, document_number_hash, document_last4, first_name, paternal_last_name, access_enabled, status)
                              values (?, ?, 'DNI', 'x', decode(md5(random()::text), 'hex'), '0000', ?, 'Obra', true, 'active') returning id", [HUAYLAS_ID, $contractor, $name])->id;
        if ($type) {
            $number = 'PH-'.substr(str_replace('-', '', $id), -10);
            DB::insert("insert into credentials (company_id, credential_type_id, contractor_worker_id, credential_number, token_hash, status, issued_at) values (?, ?, ?, ?, decode(?, 'hex'), 'enabled', now())",
                [HUAYLAS_ID, $type, $id, $number, hash('sha256', App\Modules\REC\Rules\PeopleRules::credentialToken(HUAYLAS_ID, $number))]);
        }

        return $id;
    });
}

function phType(bool $sctr = false): string
{
    return phInHuaylas(function () use ($sctr) {
        $t = DB::selectOne("insert into credential_types (company_id, code, name) values (?, ?, 'Contratista') returning id", [HUAYLAS_ID, 'PH-'.random_int(1000, 999999)])->id;
        if ($sctr) {
            DB::insert("insert into credential_requirements (company_id, credential_type_id, requirement_type, description, is_blocking) values (?, ?, 'sctr', 'Seguro SCTR', true)", [HUAYLAS_ID, $t]);
        }

        return $t;
    });
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
    DB::connection('pgsql')->rollBack(0);
    foreach ($this->flags as $f) {
        DB::connection('platform')->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('el contratista ve quién de los suyos puede entrar mañana y qué le falta a cada uno, y nadie de otra empresa', function () {
    $mine = phContractor('20100070970', 'Montajes Beltrán SAC');
    $other = phContractor('20131312955', 'Otra Contratista SAC');
    $free = phType();
    $strict = phType(true);
    $ok = phCrew($mine, 'Raul', $free);
    phCrew($mine, 'Ivan', $strict);
    phCrew($mine, 'Jaime', null);
    $foreign = phCrew($other, 'Ajeno', $free);
    phInHuaylas(function () use ($mine) {
        DB::insert("insert into contractor_accreditations (company_id, contractor_id, service_description, status, starts_on, expires_on) values (?, ?, 'Montaje', 'accredited', ?, ?)", [HUAYLAS_ID, $mine, phDay(-10), phDay(40)]);
        DB::insert("insert into contractor_requirements (company_id, applies_to, requirement_code, name, is_mandatory, is_active) values (?, 'company', ?, 'Plan de seguridad', true, true)", [HUAYLAS_ID, 'PH-'.random_int(1000, 99999)]);
        DB::insert("insert into sctr_policies (company_id, contractor_id, coverage_kind, insurer_type, insurer_name, policy_number, starts_on, ends_on, status) values (?, ?, 'health', 'eps', 'Aseguradora', 'PH-1', ?, ?, 'active')", [HUAYLAS_ID, $mine, phDay(-100), phDay(7)]);
    });
    $h = phMember('contractor_admin', $mine);

    // El tablero de la empresa principal sigue cerrado para el contratista.
    $this->getJson('/api/v1/dsh/home', $h)->assertStatus(403);
    $res = $this->getJson('/api/v1/dsh/home/mine', $h)->assertOk();
    expect($res->headers->get('Cache-Control'))->toContain('no-store');
    $r = $res->json('data.role');
    $by = collect($r['people']['items'])->keyBy(fn ($p) => explode(' ', $p['name'])[0]);
    expect($r['code'])->toBe('contractor_admin')
        ->and($r['name'])->toBe('Montajes Beltrán SAC')
        ->and($r['people']['total'])->toBe(3)
        ->and($r['people']['ready'])->toBe(1)
        ->and($by->has('Ajeno'))->toBeFalse()
        ->and($by['Raul']['ok'])->toBeTrue()
        ->and($by['Ivan']['notes'])->toBe(['Seguro SCTR'])
        ->and($by['Jaime']['notes'])->toBe(['Todavía no tiene fotocheck'])
        ->and(collect($r['papers'])->pluck('name'))->toContain('Plan de seguridad')
        ->and(collect($r['insurance']['items'])->pluck('state', 'kind')->all())->toBe(['salud' => 'expiring', 'pensión' => 'missing'])
        ->and($r['insurance']['blocks_entry'])->toBeTrue()
        ->and($r['contact']['email'])->toBe(CORPORATIVO_EMAIL);

    // Los códigos: solo los suyos, y son los mismos que lee la garita.
    $codes = $this->getJson('/api/v1/dsh/home/codes', $h)->assertOk()->json('data');
    expect(array_column($codes, 'id'))->toContain($ok)->not->toContain($foreign)->toHaveCount(2)
        ->and($codes[0]['url'])->toContain('/verificar/fotocheck/');
    $token = basename(collect($codes)->firstWhere('id', $ok)['url']);
    expect(phInHuaylas(fn () => DB::selectOne("select contractor_worker_id as id from credentials where token_hash = decode(?, 'hex')", [hash('sha256', $token)])->id))->toBe($ok);
});

it('sin acreditación nadie del contratista puede entrar, y se dice por qué', function () {
    $mine = phContractor('20100070970', 'Montajes Beltrán SAC');
    phCrew($mine, 'Raul', phType());
    $r = $this->getJson('/api/v1/dsh/home/mine', phMember('contractor_admin', $mine))->assertOk()->json('data.role');
    expect($r['people']['ready'])->toBe(0)->and($r['people']['items'][0]['notes'])->toBe(['Falta la acreditación de tu empresa']);
});

it('el capacitador ve lo que falta calificar, sus clases y quién se quedó atrás, solo de sus cursos', function () {
    [$mine, $foreign] = phInHuaylas(function () {
        $out = [];
        foreach (['Primeros auxilios', 'Curso ajeno'] as $t) {
            $c = DB::selectOne("insert into courses (company_id, code, title, status, published_at) values (?, ?, ?, 'published', now()) returning id", [HUAYLAS_ID, 'PH-'.random_int(1000, 999999), $t])->id;
            $l = DB::selectOne("insert into course_lessons (company_id, course_id, lesson_number, title, lesson_type, is_required, sort_order) values (?, ?, 1, 'Examen', 'exam', true, 1) returning id", [HUAYLAS_ID, $c])->id;
            $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status) values (?, 'x', decode(md5(random()::text), 'hex'), 'Ana', 'Atras', 'active') returning id", [HUAYLAS_ID])->id;
            $e = DB::selectOne("insert into course_enrollments (company_id, course_id, worker_id, source, status, enrolled_at) values (?, ?, ?, 'manual', 'in_progress', now() - interval '30 days') returning id", [HUAYLAS_ID, $c, $w])->id;
            DB::insert("insert into quiz_attempts (company_id, enrollment_id, lesson_id, attempt_number, status, submitted_at, source) values (?, ?, ?, 1, 'submitted', now(), 'internal')", [HUAYLAS_ID, $e, $l]);
            $f = DB::selectOne("insert into course_forums (company_id, course_id, code, title, forum_type, status) values (?, ?, 'FOR-PH', 'Consultas', 'questions', 'open') returning id", [HUAYLAS_ID, $c])->id;
            DB::insert("insert into forum_threads (company_id, forum_id, thread_number, title, author_user_id, author_enrollment_id, status, moderation_status, created_at) values (?, ?, 1, ?, ?, ?, 'open', 'published', now() - interval '5 days')", [HUAYLAS_ID, $f, "Duda de {$t}", phUser(), $e]);
            $out[] = $c;
        }
        DB::insert('insert into trainer_permissions (company_id, trainer_user_id, course_id, can_grade) values (?, ?, ?, true)', [HUAYLAS_ID, phUser(), $out[0]]);
        $t = DB::selectOne("insert into trainings (company_id, code, title, training_type, status) values (?, ?, 'Trabajo en altura', 'specific', 'scheduled') returning id", [HUAYLAS_ID, 'PH-'.random_int(1000, 999999)])->id;
        DB::insert("insert into training_sessions (company_id, training_id, session_number, starts_at, location, instructor_user_id, status) values (?, ?, 1, now() + interval '3 days', 'Planta Lurín', ?, 'scheduled'), (?, ?, 2, now() + interval '4 days', 'Ajena', null, 'scheduled')",
            [HUAYLAS_ID, $t, phUser(), HUAYLAS_ID, $t]);

        return $out;
    });
    $r = $this->getJson('/api/v1/dsh/home/mine', phMember('trainer'))->assertOk()->json('data.role');
    expect($r['grading'])->toBe([['id' => $mine, 'title' => 'Primeros auxilios', 'count' => 1]])
        ->and($r['questions']['total'])->toBe(1)->and($r['questions']['items'][0]['title'])->toBe('Duda de Primeros auxilios')->and($r['questions']['items'][0]['late'])->toBeTrue()
        ->and(array_column($r['classes'], 'place'))->toBe(['Planta Lurín'])
        ->and($r['classes'][0]['on'])->toBe(phDay(3))
        ->and(array_column($r['lagging']['courses'], 'id'))->toBe([$mine])->not->toContain($foreign)
        ->and($r['lagging']['courses'][0]['can_message'])->toBeFalse()
        ->and($r['lagging']['courses'][0]['names'])->toHaveCount(1);
});

it('el participante externo sigue en la lección exacta donde se quedó', function () {
    phInHuaylas(function () {
        $c = DB::selectOne("insert into courses (company_id, code, title, status, sequential, published_at) values (?, ?, 'Primeros auxilios', 'published', true, now()) returning id", [HUAYLAS_ID, 'PH-'.random_int(1000, 999999)])->id;
        $ids = [];
        foreach ([['Presentación', 'text', null], ['Quemaduras', 'text', 14], ['Examen final', 'exam', null]] as $i => [$t, $type, $min]) {
            $ids[] = DB::selectOne('insert into course_lessons (company_id, course_id, lesson_number, title, lesson_type, is_required, sort_order, duration_minutes, max_attempts, content_html) values (?, ?, ?, ?, ?, true, ?, ?, ?, ?) returning id',
                [HUAYLAS_ID, $c, $i + 1, $t, $type, $i, $min, $type === 'exam' ? 2 : null, $type === 'text' ? '<p>Hola</p>' : null])->id;
        }
        $done = json_encode([$ids[0] => ['done' => true]]);
        foreach ([phUser(), DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id] as $u) {
            $x = DB::selectOne("insert into external_learners (company_id, document_type, document_number, document_number_hash, document_last4, first_name, last_name, email, data_consent_at, consent_text_version, marketing_consent, source, status)
                                values (?, 'DNI', 'x', decode(md5(random()::text), 'hex'), '0000', 'Sofía', 'Externa', ?, now(), 'v1', false, 'manual', 'active') returning id", [HUAYLAS_ID, uniqid().'@externo.test'])->id;
            DB::insert("insert into course_enrollments (company_id, course_id, external_learner_id, user_id, source, status, enrolled_at, lesson_progress) values (?, ?, ?, ?, 'manual', 'in_progress', now(), ?::jsonb)", [HUAYLAS_ID, $c, $x, $u, $done]);
        }
    });
    $r = $this->getJson('/api/v1/dsh/home/mine', phMember('external_learner'))->assertOk()->json('data.role');
    expect($r['courses'])->toHaveCount(1);
    $c = $r['courses'][0];
    expect($c['total'])->toBe(3)->and($c['done'])->toBe(1)->and($c['lessons_left'])->toBe(1)->and($c['exams_left'])->toBe(1)
        ->and($c['next'])->toBe(['title' => 'Quemaduras', 'number' => 2, 'minutes' => 14, 'exam' => false])
        ->and($c['exam']['attempts_left'])->toBe(2)->and($c['exam']['open'])->toBeFalse();
});

it('los roles con tablero no reciben un bloque personal ni los códigos del contratista', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->getJson('/api/v1/dsh/home/mine', $h)->assertOk()->assertJsonPath('data.role', null);
    $this->getJson('/api/v1/dsh/home/codes', $h)->assertStatus(403);
});

it('el trabajador lee si puede trabajar hoy, qué pasó con su reporte y la charla de su área', function () {
    [$w, $cred] = phInHuaylas(function () {
        $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status) values (?, 'x', decode(md5(random()::text), 'hex'), 'Andrés', 'Medina', 'active') returning id", [HUAYLAS_ID])->id;
        $t = DB::selectOne("insert into credential_types (company_id, code, name) values (?, ?, 'Libre') returning id", [HUAYLAS_ID, 'PHW-'.random_int(1000, 99999)])->id;
        $c = DB::selectOne("insert into credentials (company_id, credential_type_id, worker_id, credential_number, token_hash, status, issued_at) values (?, ?, ?, ?, decode(md5(?), 'hex'), 'enabled', now()) returning id", [HUAYLAS_ID, $t, $w, 'PHW-'.substr($w, -8), $w])->id;
        DB::insert("insert into substandard_reports (company_id, code, report_type, origin, description, reported_at, occurred_at, is_anonymous, reporter_worker_id, status) values (?, ?, 'unsafe_condition', 'app', 'Cable pelado', now(), now(), false, ?, 'received')", [HUAYLAS_ID, 'PH-'.random_int(1000, 999999), $w]);
        DB::insert("insert into safety_talks (company_id, topic, talk_on, status) values (?, 'Cómo levantar carga', ?, 'draft')", [HUAYLAS_ID, phDay(0)]);

        return [$w, $c];
    });
    $h = phMember('worker', null, $w);
    $d = $this->getJson('/api/v1/me/worker', $h)->assertOk()->json('data.today');
    expect($d['work'])->toBe(['state' => 'ok', 'notes' => [], 'until' => null])
        ->and($d['report']['description'])->toBe('Cable pelado')
        ->and($d['talk']['topic'])->toBe('Cómo levantar carga');

    // Vencido: ya no puede; con descanso: solo dice que hoy no le toca, sin el motivo.
    phInHuaylas(fn () => DB::update('update credentials set expires_on = ? where id = ?', [phDay(-1), $cred]));
    $d = $this->getJson('/api/v1/me/worker', $h)->json('data.today.work');
    expect($d['state'])->toBe('no')->and($d['notes'])->not->toBe([]);
    phInHuaylas(fn () => DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status) values (?, ?, 'medical_leave', ?, ?, 'registered')", [HUAYLAS_ID, $w, phDay(-1), phDay(2)]));
    $res = $this->getJson('/api/v1/me/worker', $h);
    expect($res->json('data.today.work'))->toBe(['state' => 'away', 'notes' => [], 'until' => phDay(2)])->and($res->getContent())->not->toContain('medical_leave');
});
