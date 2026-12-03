<?php

// M-ATS SCR-ATS-03 (firma asistida uno tras otro en la pantalla del líder), RN-ATS-01 (al menos un ejecutor firmante además del
// supervisor) y RN-ATS-07 (con PTR habilitado, la tarea de alto riesgo exige el PETAR al crear el ATS).

use Illuminate\Support\Facades\DB;

const ATS_ROUND_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('ATS', 'PTR') and deleted_at is null", [HUAYLAS_ID]);
    $this->site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
});

function roundWorker(string $name): string
{
    $dni = (string) random_int(40000000, 49999999);

    return DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                           values (?, ?, decode(md5(?), 'hex'), ?, 'Ronda', 'active') returning id", [HUAYLAS_ID, $dni, $dni, $name])->id;
}

function roundAts(string $site): string
{
    $ats = DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, status, supervisor_user_id)
                           values (?, ?, 'Montaje de andamio', ?, current_date, 'draft', (select id from users where email = ?)) returning id",
        [HUAYLAS_ID, 'ATS-R-'.random_int(10000, 99999), $site, CORPORATIVO_EMAIL])->id;
    DB::insert("insert into ats_steps (company_id, ats_form_id, step_number, description, hazards, controls) values (?, ?, 1, 'Armar base', 'Caída', 'Arnés')", [HUAYLAS_ID, $ats]);

    return $ats;
}

it('SCR-ATS-03: los participantes firman uno tras otro en la pantalla del líder y luego firma el supervisor', function () {
    $h = $this->h;
    $ats = roundAts($this->site);
    $leader = roundWorker('Líder');
    $exec = roundWorker('Ejecutor');
    DB::insert("insert into ats_participants (company_id, ats_form_id, worker_id, role) values (?, ?, ?, 'leader'), (?, ?, ?, 'executor')",
        [HUAYLAS_ID, $ats, $leader, HUAYLAS_ID, $ats, $exec]);

    $list = $this->getJson("/api/v1/ats/forms/{$ats}/participants", $h)->assertOk()->json('data.participants');
    expect($list)->toHaveCount(2)->and($list[0]['role'])->toBe('leader')->and($list[0]['signed'])->toBeFalse()->and($list[1]['role_label'])->toBe('Ejecutor');

    $this->postJson("/api/v1/ats/participants/{$list[0]['id']}/sign", ['image' => ATS_ROUND_PNG], $h)->assertStatus(422)->assertJsonValidationErrors('assisted');
    $sig = $this->postJson("/api/v1/ats/participants/{$list[0]['id']}/sign", ['assisted' => true, 'image' => ATS_ROUND_PNG], $h)->assertCreated()->json('data.signature_id');
    $this->postJson("/api/v1/ats/participants/{$list[0]['id']}/sign", ['assisted' => true, 'image' => ATS_ROUND_PNG], $h)->assertStatus(409);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $p = DB::selectOne('select signature_id, signed_at, late_signature from ats_participants where id = ?', [$list[0]['id']]);
    expect($p->signature_id)->toBe($sig)->and($p->signed_at)->not->toBeNull()->and($p->late_signature)->toBeFalse();
    expect(DB::selectOne('select method, signer_worker_id from signatures where id = ?', [$sig]))->toMatchArray(['method' => 'assisted_in_person', 'signer_worker_id' => $leader]);

    // Solo firmó el líder: falta el ejecutor (RN-ATS-01 y todos firmados).
    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'signed_by_team'], $h)->assertStatus(422)->assertJsonValidationErrors('status');
    $this->postJson("/api/v1/ats/participants/{$list[1]['id']}/sign", ['assisted' => true, 'image' => ATS_ROUND_PNG], $h)->assertCreated();
    expect($this->getJson("/api/v1/ats/forms/{$ats}/participants", $h)->json('data.participants.1.signed'))->toBeTrue();
    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'signed_by_team'], $h)->assertOk();
});

it('RN-ATS-01: sin un ejecutor firmante el ATS no se firma aunque todos los participantes hayan firmado', function () {
    $h = $this->h;
    $ats = roundAts($this->site);
    DB::insert("insert into ats_participants (company_id, ats_form_id, worker_id, role, signed_at) values (?, ?, ?, 'leader', now()), (?, ?, ?, 'watcher', now())",
        [HUAYLAS_ID, $ats, roundWorker('Líder'), HUAYLAS_ID, $ats, roundWorker('Vigía')]);

    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'signed_by_team'], $h)->assertStatus(422)
        ->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'ejecutor'));

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into ats_participants (company_id, ats_form_id, worker_id, role, signed_at) values (?, ?, ?, 'executor', now())", [HUAYLAS_ID, $ats, roundWorker('Ejecutor')]);
    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'signed_by_team'], $h)->assertOk();
});

it('RN-ATS-07: con PTR habilitado, la tarea de alto riesgo exige vincular el PETAR al crear el ATS', function () {
    $h = $this->h;
    $base = ['task' => 'Trabajo en altura', 'site_id' => $this->site, 'performed_on' => now()->toDateString()];

    $this->postJson('/api/v1/records/ATS/ats_forms', $base + ['is_high_risk' => true], $h)->assertStatus(422)->assertJsonValidationErrors('work_permit_id');
    $this->postJson('/api/v1/records/ATS/ats_forms', $base, $h)->assertCreated();

    // Sin PTR habilitado no se exige.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'locked' where company_id = ? and module_code = 'PTR' and deleted_at is null", [HUAYLAS_ID]);
    $this->postJson('/api/v1/records/ATS/ats_forms', $base + ['is_high_risk' => true], $h)->assertCreated();
});
