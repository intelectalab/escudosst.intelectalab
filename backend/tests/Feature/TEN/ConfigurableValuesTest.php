<?php

// Valores que la ficha deja sin fijar, ahora configurables: ajustes propios de la empresa (PAS acción por actividad vencida,
// ISO antigüedad de evidencias de registro, AMB categorías de residuo, RVD indicadores de la revisión, meta del % de
// comportamiento seguro de OBS) y parámetros de la plataforma por definir (escala del comité, días calendario/hábiles del
// ausentismo, plazo de la acción reabierta, vencimiento de la solicitud de firma, tamaño de archivo y límites de la web).

use App\Core\Auth\Permissions;
use App\Core\Support\CompanySettings;
use App\Core\Tenancy\CompanyContext;
use App\Modules\DOC\FilesController;
use App\Modules\PAS\OverdueActions;
use App\Modules\REC\Rules\PpeCommitteeRules;
use App\Modules\WEB\Services\CrmService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('PAS', 'ACR', 'ISO', 'AMB', 'RVD', 'OBS', 'DES', 'COM') and deleted_at is null", [HUAYLAS_ID]);
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->uid = DB::selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
});

function cvAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    app()->instance(CompanyContext::class, new CompanyContext(HUAYLAS_ID, '', 'sst_manager', 'Huaylas', '20000000000'));
    try {
        return $fn();
    } finally {
        app()->forgetInstance(CompanyContext::class);
    }
}

it('los ajustes de la empresa se ven por módulo, se validan, quedan en la bitácora y solo los cambia quien tiene el permiso', function () {
    $list = $this->getJson('/api/v1/company-settings/PAS', $this->h)->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['key'])->toBe('pas_overdue_creates_action')->and($list[0]['value'])->toBeNull()->and($list[0]['can_edit'])->toBeTrue();

    $this->putJson('/api/v1/company-settings/pas_overdue_creates_action', ['value' => 'quizá'], $this->h)->assertStatus(422)->assertJsonValidationErrors('value');
    $this->putJson('/api/v1/company-settings/iso_record_evidence_max_age_months', ['value' => 0], $this->h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/no_existe', ['value' => 1], $this->h)->assertNotFound();
    $this->putJson('/api/v1/company-settings/pas_overdue_creates_action', ['value' => true], $this->h)->assertOk()->assertJsonPath('data.value', true);
    expect($this->getJson('/api/v1/company-settings/PAS', $this->h)->json('data.0.value'))->toBeTrue();

    $log = DB::selectOne("select changes from audit_logs where action = 'company_setting_changed' and company_id = ? order by created_at desc limit 1", [HUAYLAS_ID]);
    expect(json_decode($log->changes, true))->toMatchArray(['key' => 'pas_overdue_creates_action', 'before' => null, 'after' => true]);

    // Fila propia de la empresa, con vigencia, y no se confunde con la de otra empresa.
    expect(DB::selectOne("select count(*) as n from legal_parameters where key = 'pas_overdue_creates_action' and company_id = ? and deleted_at is null", [HUAYLAS_ID])->n)->toBe(1);
    expect(CompanySettings::value('pas_overdue_creates_action', ANDINAS_ID))->toBeNull();

    // Quitar el valor (null) lo deja sin fijar.
    $this->putJson('/api/v1/company-settings/pas_overdue_creates_action', ['value' => null], $this->h)->assertOk()->assertJsonPath('data.value', null);

    $role = DB::selectOne("select id from roles where account_id is null and code = 'worker'")->id;
    DB::update('update memberships set role_id = ? where user_id = ? and company_id = ?', [$role, $this->uid, HUAYLAS_ID]);
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->putJson('/api/v1/company-settings/pas_overdue_creates_action', ['value' => true], $this->h)->assertForbidden();
});

it('PAS: con el ajuste activo, la actividad que no se ejecutó el mes anterior abre una acción correctiva una sola vez', function () {
    $prev = now('America/Lima')->startOfMonth()->subMonth();
    $program = DB::selectOne("select id from annual_programs where company_id = ? and year = ? and status in ('approved', 'in_execution') and deleted_at is null limit 1", [HUAYLAS_ID, $prev->year])?->id
        ?? DB::selectOne("insert into annual_programs (company_id, year, title, status) values (?, ?, 'Programa de prueba', 'approved') returning id", [HUAYLAS_ID, $prev->year])->id;
    $act = DB::selectOne("insert into program_activities (company_id, program_id, title, responsible_user_id, planned_months, status)
                          values (?, ?, 'Simulacro de sismo', ?, ?::smallint[], 'planned') returning id", [HUAYLAS_ID, $program, $this->uid, '{'.$prev->month.'}'])->id;
    $count = fn () => (int) DB::selectOne("select count(*) as n from corrective_actions where source_type = 'other' and source_id = ? and deleted_at is null", [$act])->n;

    expect(OverdueActions::daily(DB::connection(), HUAYLAS_ID))->toBe(0)->and($count())->toBe(0);

    $this->putJson('/api/v1/company-settings/pas_overdue_creates_action', ['value' => true], $this->h)->assertOk();
    OverdueActions::daily(DB::connection(), HUAYLAS_ID);
    OverdueActions::daily(DB::connection(), HUAYLAS_ID);
    expect($count())->toBe(1);
    $a = DB::selectOne('select title, responsible_user_id, due_on from corrective_actions where source_id = ?', [$act]);
    expect($a->title)->toContain('Simulacro de sismo')->and($a->responsible_user_id)->toBe($this->uid)
        ->and($a->due_on)->toBe(now('America/Lima')->endOfMonth()->toDateString());

    // Ejecutada en su mes, no genera acción.
    $done = DB::selectOne("insert into program_activities (company_id, program_id, title, responsible_user_id, planned_months, status)
                           values (?, ?, 'Charla de orden', ?, ?::smallint[], 'planned') returning id", [HUAYLAS_ID, $program, $this->uid, '{'.$prev->month.'}'])->id;
    DB::insert('insert into activity_executions (company_id, activity_id, executed_on) values (?, ?, ?)', [HUAYLAS_ID, $done, $prev->toDateString()]);
    OverdueActions::daily(DB::connection(), HUAYLAS_ID);
    expect((int) DB::selectOne('select count(*) as n from corrective_actions where source_id = ?', [$done])->n)->toBe(0);
});

it('ISO: la evidencia de un registro sin revisar en los meses fijados por la empresa deja la cláusula por revisar', function () {
    $m = $this->getJson('/api/v1/iso/matrix', $this->h)->assertOk()->json('data');
    $clause = DB::selectOne('select c.id, c.clause_code from iso_clauses c join iso_standards s on s.id = c.iso_standard_id where s.code = ? and c.deleted_at is null order by c.sort_order limit 1', [$m['code']]);
    DB::update('update iso_evidences set deleted_at = now() where iso_clause_id in (select id from iso_clauses where clause_code = ?) and deleted_at is null', [$clause->clause_code]);
    DB::insert("insert into iso_evidences (company_id, iso_clause_id, description, source_module, source_type, source_id, last_reviewed_on, status)
                values (?, ?, 'Registro de capacitaciones', 'CAP', 'training_sessions', ?, current_date - 800, 'implemented')", [HUAYLAS_ID, $clause->id, $this->uid]);
    $coverage = fn () => collect($this->getJson('/api/v1/iso/matrix?standard='.$m['code'], $this->h)->json('data.clauses'))->firstWhere('clause', $clause->clause_code)['coverage'];

    expect($coverage())->toBe('covered');
    $this->putJson('/api/v1/company-settings/iso_record_evidence_max_age_months', ['value' => 24], $this->h)->assertOk()->assertJsonPath('data.value', 24);
    expect($coverage())->toBe('review');
    $this->putJson('/api/v1/company-settings/iso_record_evidence_max_age_months', ['value' => 36], $this->h)->assertOk();
    expect($coverage())->toBe('covered');
});

it('AMB: con categorías fijadas, el residuo solo acepta una de ellas', function () {
    $site = DB::selectOne('select id from sites where company_id = ? order by is_main desc limit 1', [HUAYLAS_ID])->id;
    $base = ['site_id' => $site, 'waste_type' => 'non_hazardous', 'description' => 'Cartón', 'quantity' => 3, 'unit' => 'kg', 'generated_on' => now()->subDay()->toDateString()];
    $this->postJson('/api/v1/records/AMB/waste_records', $base + ['category' => 'Cualquiera'], $this->h)->assertCreated();

    $this->putJson('/api/v1/company-settings/amb_waste_categories', ['value' => ['Papel y cartón', 'Plásticos', 'Papel y cartón']], $this->h)
        ->assertOk()->assertJsonPath('data.value', ['Papel y cartón', 'Plásticos']);
    $this->postJson('/api/v1/records/AMB/waste_records', $base + ['category' => 'Cualquiera'], $this->h)->assertStatus(422)->assertJsonValidationErrors('category');
    $this->postJson('/api/v1/records/AMB/waste_records', $base + ['category' => 'Plásticos'], $this->h)->assertCreated();
});

it('RVD: los indicadores elegidos por la empresa entran en las entradas de la revisión', function () {
    $this->putJson('/api/v1/company-settings/rvd_review_kpis', ['value' => ['no_existe']], $this->h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/rvd_review_kpis', ['value' => ['corrective_actions_overdue']], $this->h)->assertOk();

    $id = $this->postJson('/api/v1/records/RVD/management_reviews', ['year' => (int) now()->year, 'title' => 'Revisión con indicadores'], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/RVD/management_reviews/{$id}", ['status' => 'in_progress'], $this->h)->assertOk();
    $inputs = $this->getJson("/api/v1/records/RVD/management_reviews/{$id}", $this->h)->json('data.inputs');
    $inputs = is_string($inputs) ? json_decode($inputs, true) : $inputs;
    expect(array_column($inputs['indicadores'], 'codigo'))->toBe(['corrective_actions_overdue']);
});

it('OBS: la meta del % de comportamiento seguro la fija la empresa; sin meta no hay color', function () {
    $def = DB::selectOne("select formula_key, unit, direction, green_threshold from kpi_definitions where code = 'safe_behavior' and company_id is null");
    expect($def->formula_key)->toBe('bbs_safe_pct')->and($def->green_threshold)->toBeNull();

    $this->putJson('/api/v1/company-settings/kpi:safe_behavior', ['value' => ['green' => 80, 'amber' => 90]], $this->h)->assertStatus(422)->assertJsonValidationErrors('amber');
    $this->putJson('/api/v1/company-settings/kpi:safe_behavior', ['value' => ['green' => 120]], $this->h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/kpi:safe_behavior', ['value' => ['green' => 90, 'amber' => 75]], $this->h)->assertOk()->assertJsonPath('data.value.green', 90);
    $row = DB::selectOne("select green_threshold, amber_threshold from kpi_definitions where code = 'safe_behavior' and company_id = ? and deleted_at is null", [HUAYLAS_ID]);
    expect((float) $row->green_threshold)->toBe(90.0)->and((float) $row->amber_threshold)->toBe(75.0);
    expect(collect($this->getJson('/api/v1/company-settings/OBS', $this->h)->json('data'))->firstWhere('key', 'kpi:safe_behavior')['value'])->toBe(['green' => 90, 'amber' => 75]);

    $this->putJson('/api/v1/company-settings/kpi:safe_behavior', ['value' => null], $this->h)->assertOk();
    $this->putJson('/api/v1/company-settings/kpi:safe_behavior', ['value' => ['green' => 85]], $this->h)->assertOk();
    expect((int) DB::selectOne("select count(*) as n from kpi_definitions where code = 'safe_behavior' and company_id = ?", [HUAYLAS_ID])->n)->toBe(1);
});

it('COM: la escala de miembros del comité se lee del parámetro por tramos de trabajadores activos', function () {
    expect(cvAs(fn () => PpeCommitteeRules::scaleMembers()))->toBeNull();
    $workers = (int) cvAs(fn () => DB::selectOne("select count(*) as n from workers where deleted_at is null and status = 'active'")->n);
    companyParamForTests(HUAYLAS_ID, 'committee_members_scale', json_encode([['desde' => 0, 'hasta' => $workers - 1, 'miembros' => 2], ['desde' => $workers, 'hasta' => null, 'miembros' => 6]]), 'json');
    expect(cvAs(fn () => PpeCommitteeRules::scaleMembers()))->toBe([6, $workers]);
});

it('DES: los días perdidos se cuentan en calendario o, si la plataforma lo fija, en días hábiles', function () {
    $month = '2027-02';
    $days = fn () => $this->getJson("/api/v1/des/indicators?month={$month}", $this->h)->assertOk()->json('data');
    $before = $days();
    expect($before['days_mode'])->toBe('calendar');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $worker = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                            values (?, '70000777', decode(md5('70000777'), 'hex'), 'Ausente', 'Prueba', 'active') returning id", [HUAYLAS_ID])->id;
    DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on) values (?, ?, 'permission', '2027-02-01', '2027-02-07')", [HUAYLAS_ID, $worker]);
    expect($days()['kpis']['lost_days'] - $before['kpis']['lost_days'])->toBe(7);

    companyParamForTests(HUAYLAS_ID, 'lost_days_mode', 'business');
    DB::update("update absences set deleted_at = now() where worker_id = ? and starts_on = '2027-02-01'", [$worker]);
    $base = $days();
    DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on) values (?, ?, 'permission', '2027-02-01', '2027-02-07')", [HUAYLAS_ID, $worker]);
    $after = $days();
    expect($after['days_mode'])->toBe('business')->and($after['kpis']['lost_days'] - $base['kpis']['lost_days'])->toBe(5);
});

it('ACR: la acción reabierta vence en los días del parámetro o, sin valor, en el plazo que tuvo la original', function () {
    $verify = function (int $dueIn) {
        $me = $this->uid;
        $id = $this->postJson('/api/v1/records/ACR/corrective_actions', ['source_type' => 'other', 'description' => 'Pedido de gerencia', 'title' => 'Reabrir '.$dueIn,
            'responsible_user_id' => $me, 'due_on' => now('America/Lima')->addDays($dueIn)->toDateString()], $this->h)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/records/ACR/action_evidences', ['corrective_action_id' => $id, 'evidence_type' => 'photo', 'description' => 'Hecho'], $this->h)->assertCreated();
        $this->patchJson("/api/v1/records/ACR/corrective_actions/{$id}", ['status' => 'pending_verification'], $this->h)->assertOk();
        DB::update('update corrective_actions set responsible_user_id = ? where id = ?', ['01900000-0000-7000-8000-000000000301', $id]);
        $this->patchJson("/api/v1/records/ACR/corrective_actions/{$id}", ['status' => 'verified', 'effectiveness' => 'not_effective', 'verification_notes' => 'No funcionó'] + SOLE, $this->h)->assertOk();

        return DB::selectOne('select due_on from corrective_actions where title = ? and deleted_at is null', ['Repetir: Reabrir '.$dueIn])->due_on;
    };
    $today = now('America/Lima');
    expect($verify(9))->toBe($today->copy()->addDays(9)->toDateString());
    companyParamForTests(HUAYLAS_ID, 'acr_reopen_due_days', '20', 'integer');
    expect($verify(4))->toBe($today->copy()->addDays(20)->toDateString());
});

it('FIR: la solicitud de firma sin vencimiento toma los días del parámetro; sin valor queda sin vencimiento', function () {
    $insert = fn () => DB::selectOne("insert into signature_requests (company_id, subject_type, subject_id, document_hash, signer_user_id, role_in_document)
                                      values (?, 'management_reviews', ?, '\\x00'::bytea, ?, 'approver') returning expires_at", [HUAYLAS_ID, $this->uid, $this->uid])->expires_at;
    expect($insert())->toBeNull();
    companyParamForTests(HUAYLAS_ID, 'signature_request_ttl_days', '10', 'integer');
    $exp = $insert();
    expect(substr((string) $exp, 0, 10))->toBe(now()->addDays(10)->toDateString());
});

it('DOC y WEB: tamaño de archivo, saltos de redirección, reintentos del CRM y logo se leen del parámetro; sin valor rige el tope técnico', function () {
    expect(cvAs(fn () => FilesController::maxSizeMb()))->toBe(15)
        ->and(cvAs(fn () => CrmService::maxAttempts()))->toBe(CrmService::MAX_ATTEMPTS);
    companyParamForTests(HUAYLAS_ID, 'file_max_size_mb', '5', 'integer');
    companyParamForTests(HUAYLAS_ID, 'web.crm_max_attempts', '3', 'integer');
    expect(cvAs(fn () => FilesController::maxSizeMb()))->toBe(5)
        ->and(cvAs(fn () => CrmService::maxAttempts()))->toBe(3);
});

it('RIS: la meta del % RISST entregado la fija la empresa desde la página del módulo', function () {
    expect(collect($this->getJson('/api/v1/company-settings/RIS', $this->h)->json('data'))->firstWhere('key', 'kpi:risst_delivered')['value'])->toBeNull();
    $this->putJson('/api/v1/company-settings/kpi:risst_delivered', ['value' => ['green' => 95, 'amber' => 80]], $this->h)->assertOk();
    $row = DB::selectOne("select green_threshold, amber_threshold from kpi_definitions where code = 'risst_delivered' and company_id = ? and deleted_at is null", [HUAYLAS_ID]);
    expect((float) $row->green_threshold)->toBe(95.0)->and((float) $row->amber_threshold)->toBe(80.0);
});

it('la empresa pone su propio valor sobre el general en el aula y en los vencimientos de capacitación', function () {
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('AUL', 'CAP') and deleted_at is null", [HUAYLAS_ID]);
    $admin = DB::selectOne("select id from roles where account_id is null and code = 'account_admin'")->id;
    DB::update('update memberships set role_id = ? where user_id = ? and company_id = ?', [$admin, $this->uid, HUAYLAS_ID]);
    app('auth')->forgetGuards();
    Permissions::flush();
    foreach ([['AUL', 'aul_idle_minutes', 5, 12, 121], ['CAP', 'training_expiry_notice_days', 30, 60, 366]] as [$module, $key, $general, $own, $tooMuch]) {
        $row = fn () => collect($this->getJson("/api/v1/company-settings/{$module}", $this->h)->assertOk()->json('data'))->firstWhere('key', $key);
        expect($row())->toMatchArray(['value' => null, 'general' => $general, 'can_edit' => true]);
        $this->putJson("/api/v1/company-settings/{$key}", ['value' => $tooMuch], $this->h)->assertStatus(422);
        $this->putJson("/api/v1/company-settings/{$key}", ['value' => $own], $this->h)->assertOk();
        expect($row())->toMatchArray(['value' => $own, 'general' => $general]);
        expect((int) cvAs(fn () => App\Core\Support\LegalParams::number($key, 0)))->toBe($own);
    }
    expect(cvAs(fn () => App\Modules\AUL\Heartbeats::idleSeconds()))->toBe(12 * 60);
    // Otra empresa sigue con el valor general; al quitarlo, esta también.
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(App\Modules\AUL\Heartbeats::idleSeconds())->toBe(5 * 60);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $this->putJson('/api/v1/company-settings/aul_idle_minutes', ['value' => null], $this->h)->assertOk();
    expect(cvAs(fn () => App\Modules\AUL\Heartbeats::idleSeconds()))->toBe(5 * 60);
});
