<?php

// ESC-AUL-22 y ESC-AUL-27: reglas del aula con su valor y de dónde viene, y consumo de video por mes, curso y video.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    foreach ($this->flags as $f) {
        DB::connection('platform')->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

it('muestra cada regla con su origen: general, de la empresa o del curso', function () {
    $row = fn (string $key, string $q = '') => collect($this->getJson('/api/v1/aul/admin/params'.$q, $this->h)->assertOk()->json('data.rows'))->firstWhere('key', $key);
    expect($row('aul.quiz_max_attempts'))->toMatchArray(['value' => 3, 'origin' => 'platform']);
    expect($row('aul.passing_score_default'))->toMatchArray(['value' => null, 'origin' => 'none']);
    expect($row('aul.quiz_answers_disclosure')['value'])->toBe('Solo después de aprobar');

    $this->putJson('/api/v1/company-settings/aul.quiz_max_attempts', ['value' => 5], $this->h)->assertOk();
    $c = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Reglas '.uniqid(), 'hours' => 1], $this->h)->assertCreated()->json('data.id');
    expect($row('aul.quiz_max_attempts', "?course_id={$c}"))->toMatchArray(['value' => 5, 'origin' => 'company']);
    $c2 = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Reglas '.uniqid(), 'hours' => 1, 'max_attempts' => 2, 'passing_score' => 80], $this->h)->assertCreated()->json('data.id');
    expect($row('aul.quiz_max_attempts', "?course_id={$c2}"))->toMatchArray(['value' => 2, 'origin' => 'course'])
        ->and($row('aul.passing_score_default', "?course_id={$c2}"))->toMatchArray(['value' => 80, 'origin' => 'course']);
});

it('no publica un curso con evaluación sin nota mínima propia ni de la empresa', function () {
    $c = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Sin nota '.uniqid(), 'hours' => 1], $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/aul/admin/courses/{$c}/lessons", ['lesson_type' => 'exam', 'title' => 'Final', 'num_questions' => 1], $this->h)->assertCreated();
    $text = 'Falta la nota mínima para aprobar';
    expect(json_encode($this->postJson("/api/v1/aul/admin/courses/{$c}/publish", ['publish' => true], $this->h)->assertStatus(422)->json(), JSON_UNESCAPED_UNICODE))->toContain($text);
    $this->putJson('/api/v1/company-settings/aul.passing_score_default', ['value' => 75], $this->h)->assertOk();
    expect(json_encode($this->postJson("/api/v1/aul/admin/courses/{$c}/publish", ['publish' => true], $this->h)->assertStatus(422)->json(), JSON_UNESCAPED_UNICODE))->not->toContain($text);
});

it('suma los minutos de video por curso y video, y señala los que nadie vio en el mes', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $c = $this->postJson('/api/v1/aul/admin/courses', ['title' => 'Con video '.uniqid(), 'hours' => 1], $this->h)->assertCreated()->json('data.id');
    $conn = DB::selectOne("insert into media_connections (company_id, provider, name, credentials_secret_ref) values (?, 'vimeo', ?, 'enc://prueba') returning id", [HUAYLAS_ID, 'C'.uniqid()])->id;
    $asset = fn (string $t) => DB::selectOne("insert into media_assets (company_id, media_connection_id, provider, external_id, title, processing_status, ready_at, size_mb, created_at) values (?, ?, 'vimeo', gen_random_uuid()::text, ?, 'ready', now(), 100, now() - interval '3 months') returning id", [HUAYLAS_ID, $conn, $t])->id;
    [$seen, $idle] = [$asset('Visto'), $asset('Olvidado')];
    $lesson = DB::selectOne("insert into course_lessons (company_id, course_id, lesson_number, title, lesson_type, sort_order, media_asset_id) values (?, ?, 1, 'Video', 'video', 1, ?) returning id", [HUAYLAS_ID, $c, $seen])->id;
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(40000000, 79999999), 'first_name' => 'Ve', 'paternal_last_name' => 'Video'], $this->h)->assertCreated()->json('data.id');
    $e = DB::selectOne('insert into course_enrollments (company_id, course_id, worker_id) values (?, ?, ?) returning id', [HUAYLAS_ID, $c, $w])->id;
    DB::insert('insert into learning_activity_sessions (company_id, enrollment_id, lesson_id, client_session_id, started_at, last_heartbeat_at, video_seconds) values (?, ?, ?, gen_random_uuid(), now(), now(), 600)', [HUAYLAS_ID, $e, $lesson]);

    $d = $this->getJson('/api/v1/aul/admin/video/usage', $this->h)->assertOk()->json('data');
    expect(collect($d['courses'])->firstWhere('id', $c))->toMatchArray(['minutes' => 10, 'people' => 1])
        ->and(collect($d['videos'])->firstWhere('id', $seen))->toMatchArray(['minutes' => 10, 'idle' => false, 'in_use' => true])
        ->and(collect($d['videos'])->firstWhere('id', $idle))->toMatchArray(['minutes' => 0, 'idle' => true, 'in_use' => false])
        ->and($d['months'])->toHaveCount(12)->and($d['months'][0]['minutes'])->toBeGreaterThanOrEqual(10)->and($d['storage_mb'])->toBeGreaterThanOrEqual(200);
    // Un mes sin reproducciones.
    $past = $this->getJson('/api/v1/aul/admin/video/usage?month='.now('America/Lima')->subMonthsNoOverflow(1)->format('Y-m'), $this->h)->assertOk()->json('data');
    expect(collect($past['videos'])->firstWhere('id', $seen)['idle'])->toBeTrue();
    $this->getJson('/api/v1/aul/admin/video/usage?month=2026-13', $this->h)->assertStatus(422);
});
