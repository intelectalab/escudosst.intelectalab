<?php

// Revisión del análisis externo (commit 370f727), parte REC/REG/EMO/PSI/TRB/VUL/Core: permisos que el cliente no puede
// esquivar mandando otros campos, alcance por sede en VUL, «solo lo suyo» en el informe de EPP, anonimato psicosocial,
// respuesta idempotente cifrada en rutas médicas y el usuario de la cola en la carga de trabajadores.

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Modules\EMO\MedicalCipher;
use App\Modules\PSI\PsychosocialSurvey;
use App\Modules\TRB\ImportWorkersJob;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    // En una base nueva, Gestión del cambio viene bloqueado para esta empresa: se enciende solo durante la prueba.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'MOC' and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
});

afterEach(function () {
    Scope::flush();
    Permissions::flush();
});

/** Membresía de prueba en Huaylas (solo durante la prueba) y sus cabeceras. */
function arAs(string $email, string $role, ?string $workerId = null): array
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
    $rid = DB::selectOne('select id from roles where account_id is null and code = ?', [$role])->id;
    $mid = DB::selectOne("insert into memberships (company_id, user_id, role_id, status, accepted_at, worker_id) values (?, ?, ?, 'active', now(), ?) returning id",
        [HUAYLAS_ID, $uid, $rid, $workerId])->id;
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    app()->forgetInstance(CompanyContext::class);

    return ['h' => authHeaders(tokenFor($email), HUAYLAS_ID), 'uid' => $uid, 'membership' => $mid];
}

function arDb(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

it('RN-MOC-01: quien no aprueba revisiones no se pone como revisor para decidir; el revisor ya asignado sí decide', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $c = $this->postJson('/api/v1/records/MOC/change_requests', ['title' => 'Cambio de prueba', 'change_type' => 'process', 'description' => 'Prueba'], $sst)
        ->assertCreated()->json('data.id');
    $con = arAs(ESENCIAL_EMAIL, 'consultant');

    // Se asigna a sí mismo y decide en la misma petición: no.
    $this->postJson('/api/v1/records/MOC/change_reviews', ['change_request_id' => $c, 'reviewer_user_id' => $con['uid'], 'review_area' => 'SST', 'decision' => 'approve'], $con['h'])
        ->assertStatus(422)->assertJsonValidationErrors('decision');
    // Asignada a otra persona: no se cambia el revisor por uno mismo al decidir.
    $boss = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $r = $this->postJson('/api/v1/records/MOC/change_reviews', ['change_request_id' => $c, 'reviewer_user_id' => $boss, 'review_area' => 'SST'], $con['h'])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/MOC/change_reviews/{$r}", ['reviewer_user_id' => $con['uid'], 'decision' => 'approve'], $con['h'])
        ->assertStatus(422)->assertJsonValidationErrors('decision');

    // El Jefe SST lo asigna: ahora el revisor asignado registra su decisión.
    $r2 = $this->postJson('/api/v1/records/MOC/change_reviews', ['change_request_id' => $c, 'reviewer_user_id' => $con['uid'], 'review_area' => 'Mantenimiento'], $sst)
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/MOC/change_reviews/{$r2}", ['decision' => 'approve'], $con['h'])->assertOk();
});

it('RN-MOC-03: el nivel de impacto no se cambia después de enviar el cambio (no se baja a «bajo» al aprobar)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $c = $this->postJson('/api/v1/records/MOC/change_requests', ['title' => 'Nueva línea', 'change_type' => 'process', 'description' => 'Prueba'], $h)
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/MOC/change_requests/{$c}", ['status' => 'submitted', 'impact_level' => 'high'], $h)->assertOk();
    $this->patchJson("/api/v1/records/MOC/change_requests/{$c}", ['status' => 'under_review'], $h)->assertOk();
    $this->patchJson("/api/v1/records/MOC/change_requests/{$c}", ['status' => 'approved', 'impact_level' => 'low'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('impact_level');
    expect(arDb(fn () => DB::selectOne('select impact_level, status from change_requests where id = ?', [$c])))
        ->impact_level->toBe('high')->status->toBe('under_review');
});

it('una versión aprobada de la política no cambia su contenido antes de publicarse', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $id = $this->postJson('/api/v1/records/POL/sst_policies', ['title' => 'Política SST', 'content_html' => '<p>Texto firmado</p>'], $h)->assertCreated()->json('data.id');
    arDb(fn () => DB::update("update sst_policies set prepared_by = ?, status = 'approved', approved_at = now() where id = ?", ['01900000-0000-7000-8000-000000000301', $id]));
    $this->patchJson("/api/v1/records/POL/sst_policies/{$id}", ['content_html' => '<p>Otro texto</p>'], $h)->assertStatus(409);
    $this->patchJson("/api/v1/records/POL/sst_policies/{$id}", ['status' => 'current', 'title' => 'Otro título'], $h)->assertStatus(409);
    expect(arDb(fn () => DB::selectOne('select content_html from sst_policies where id = ?', [$id])->content_html))->toContain('Texto firmado');
});

it('el trabajador solo abre su propia constancia de entregas de EPP', function () {
    $boss = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $mine = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '63636301', 'first_name' => 'Yo', 'paternal_last_name' => 'Epp'], $boss)->assertCreated()->json('data.id');
    $other = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '63636302', 'first_name' => 'Otro', 'paternal_last_name' => 'Epp'], $boss)->assertCreated()->json('data.id');
    // El Jefe SST ve la de cualquiera (antes de cambiar de usuario: en la prueba el guard recuerda al último que entró).
    $this->getJson("/api/v1/reports/ppe_deliveries/worker/{$other}", $boss)->assertOk();

    $w = arAs(ESENCIAL_EMAIL, 'worker', $mine);
    $this->getJson("/api/v1/reports/ppe_deliveries/worker/{$other}", $w['h'])->assertNotFound();
    $this->getJson("/api/v1/reports/ppe_deliveries/worker/{$mine}", $w['h'])->assertOk();
});

it('VUL: con alcance de una sede no se revisa ni se crea la adecuación de un trabajador de otra sede', function () {
    $boss = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $sites = arDb(fn () => [
        'a' => DB::selectOne("insert into sites (company_id, code, name) values (?, 'AR-A', 'Sede Análisis A') returning id", [HUAYLAS_ID])->id,
        'b' => DB::selectOne("insert into sites (company_id, code, name) values (?, 'AR-B', 'Sede Análisis B') returning id", [HUAYLAS_ID])->id,
    ]);
    $wa = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '64646411', 'first_name' => 'Ana', 'paternal_last_name' => 'Sede', 'current_site_id' => $sites['a']], $boss)
        ->assertCreated()->json('data.id');
    $wb = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '64646412', 'first_name' => 'Beto', 'paternal_last_name' => 'Otra', 'current_site_id' => $sites['b']], $boss)
        ->assertCreated()->json('data.id');
    $s = arAs(ESENCIAL_EMAIL, 'sst_manager');
    arDb(fn () => DB::insert("insert into membership_scopes (company_id, membership_id, scope_type, site_id) values (?, ?, 'site', ?)", [HUAYLAS_ID, $s['membership'], $sites['a']]));
    Scope::flush();

    $this->postJson('/api/v1/vul/compatibility', ['worker_id' => $wb], $s['h'])->assertNotFound();
    $this->postJson('/api/v1/vul/adjustments', ['worker_id' => $wb, 'adjustment_category' => 'other', 'description' => 'Prueba', 'starts_on' => now()->toDateString()], $s['h'])
        ->assertNotFound();
    $this->postJson('/api/v1/vul/compatibility', ['worker_id' => $wa], $s['h'])->assertOk();
});

it('RN-PSI-02: un grupo oculto no se puede despejar restando las áreas visibles del total', function () {
    $min = (int) arDb(fn () => LegalParams::number('psychosocial_min_responses_report', 5));
    if ($min < 2) {
        $this->markTestSkipped('El mínimo de respuestas por grupo es menor que 2: no hay grupos ocultos.');
    }
    [$survey, $areas] = arDb(function () use ($min) {
        $site = DB::selectOne("insert into sites (company_id, code, name) values (?, 'AR-PSI', 'Sede PSI') returning id", [HUAYLAS_ID])->id;
        $areas = [];
        foreach (['A' => $min + 5, 'B' => $min + 1, 'C' => 1] as $code => $n) {
            $areas[$code] = DB::selectOne('insert into areas (company_id, site_id, code, name) values (?, ?, ?, ?) returning id', [HUAYLAS_ID, $site, 'AR-PSI-'.$code, 'Área '.$code])->id;
        }
        $s = DB::selectOne("insert into psychosocial_surveys (company_id, title, instrument, questions, status) values (?, 'Encuesta de prueba', 'custom', ?::jsonb, 'closed') returning *",
            [HUAYLAS_ID, json_encode(PsychosocialSurvey::defaultQuestions())]);
        foreach (['A' => $min + 5, 'B' => $min + 1, 'C' => 1] as $code => $n) {
            for ($i = 0; $i < $n; $i++) {
                DB::insert("insert into psychosocial_responses (company_id, survey_id, respondent_token_hash, area_id, answers) values (?, ?, decode(md5(random()::text), 'hex'), ?, '{}'::jsonb)",
                    [HUAYLAS_ID, $s->id, $areas[$code]]);
            }
        }

        return [$s, $areas];
    });

    $r = arDb(fn () => PsychosocialSurvey::results($survey));
    $shown = array_column($r['areas'], 'area_id');
    // C (1 respuesta) se oculta y, como sola se despejaría, también la menor visible (B); A queda.
    expect($shown)->toBe([$areas['A']])
        ->and($r['hidden_responses'])->toBeGreaterThanOrEqual($min)
        ->and($r['responses'])->toBe(2 * $min + 7);
});

it('Idempotency-Key en una ruta médica guarda la respuesta cifrada y la repite igual', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '65656501', 'first_name' => 'Idem', 'paternal_last_name' => 'Potente'], $h)->assertCreated()->json('data.id');
    $key = (string) Str::uuid();
    $first = $this->postJson('/api/v1/vul/compatibility', ['worker_id' => $w], $h + ['Idempotency-Key' => $key])->assertOk();
    $row = DB::connection('platform')->selectOne("select scope_hash, response_body from idempotency_keys where idempotency_key = ? and route = 'POST /api/v1/vul/compatibility'", [$key]);
    try {
        expect($row)->not->toBeNull()
            ->and($row->response_body)->not->toContain($w)
            ->and(MedicalCipher::decrypt($row->response_body))->toBe($first->getContent());
        $this->postJson('/api/v1/vul/compatibility', ['worker_id' => $w], $h + ['Idempotency-Key' => $key])
            ->assertOk()->assertHeader('Idempotent-Replay', 'true')->assertExactJson($first->json());
    } finally {
        DB::connection('platform')->delete('delete from idempotency_keys where scope_hash = ?', [$row?->scope_hash]);
    }
});

it('la carga de trabajadores en la cola no deja al proceso con el usuario de la carga', function () {
    $m = arDb(fn () => DB::selectOne('select m.id, m.user_id from memberships m join users u on u.id = m.user_id where u.email = ? and m.company_id = ?', [CORPORATIVO_EMAIL, HUAYLAS_ID]));
    app()->forgetInstance(CompanyContext::class);
    Auth::forgetUser();
    $job = new ImportWorkersJob((string) Str::uuid(), $m->user_id,
        ['companyId' => HUAYLAS_ID, 'membershipId' => $m->id, 'roleCode' => 'sst_manager', 'companyName' => 'Huaylas', 'ruc' => '20100000001'], 'upsert', []);
    $job->handle();
    expect(Auth::user())->toBeNull()
        ->and(app()->bound(CompanyContext::class))->toBeFalse();
});
