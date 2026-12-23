<?php

// Separación de funciones (Approvers::secondPerson): nadie da el visto bueno a lo que él mismo preparó si otra persona de la
// empresa puede hacerlo. Si es la única con el permiso, lo hace escribiendo el motivo, que queda en el historial.

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

/** Agrega a la empresa Huaylas a otro usuario de prueba con ese rol y devuelve sus cabeceras. */
function spMember(string $email, string $role): array
{
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) select ?, ?, id, 'active', now() from roles where code = ? and account_id is null", [HUAYLAS_ID, $uid, $role]);

    return authHeaders(tokenFor($email), HUAYLAS_ID);
}

function spAssessment(array $h): array
{
    $a = test()->postJson('/api/v1/records/LBA/baseline_assessments', ['title' => 'Diagnóstico propio'], $h)->assertCreated()->json('data.id');
    $file = test()->post('/api/v1/files', ['file' => UploadedFile::fake()->image('politica.jpg'), 'module' => 'LBA'], $h)->assertCreated()->json('data.id');
    $i = test()->postJson('/api/v1/records/LBA/baseline_items', ['assessment_id' => $a, 'lineament_code' => 'L1', 'item_code' => '1.1', 'question' => '¿Hay política?',
        'result' => 'compliant', 'evidence_file_id' => $file], $h)->assertCreated()->json('data.id');
    test()->patchJson("/api/v1/records/LBA/baseline_assessments/{$a}", ['status' => 'in_review'], $h)->assertOk();

    return [$a, $i];
}

it('la única persona con permiso aprueba lo suyo solo con un motivo, que queda en el historial', function () {
    [$a, $i] = spAssessment($this->h);
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'], $this->h)->assertStatus(409)->assertJsonPath('type', 'sole_reason_required');
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted', 'sole_reason' => 'corto'], $this->h)->assertStatus(409);
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'] + SOLE, $this->h)->assertOk();
    $this->postJson("/api/v1/lba/assessments/{$a}/decision", ['decision' => 'approve'], $this->h)->assertStatus(409)->assertJsonPath('type', 'sole_reason_required');
    $this->postJson("/api/v1/lba/assessments/{$a}/decision", ['decision' => 'approve'] + SOLE, $this->h)->assertOk()->assertJsonPath('data.status', 'approved');
    $history = $this->getJson("/api/v1/records/LBA/baseline_assessments/{$a}/history", $this->h)->assertOk()->json('data');
    expect(collect($history)->flatMap(fn ($x) => $x['changes'])->pluck('to'))->toContain(SOLE['sole_reason']);
});

it('si el comité puede hacerlo, el administrador no aprueba lo suyo y el comité sí', function () {
    [$a, $i] = spAssessment($this->h);
    $com = spMember(ESENCIAL_EMAIL, 'committee_member');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'] + SOLE, $this->h)->assertStatus(409)->assertJsonPath('type', 'second_person');
    expect($this->getJson("/api/v1/lba/assessments/{$a}/evidence", $this->h)->assertOk()->json('others'))->toHaveCount(1);

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/lba/assessments/{$a}/evidence", $com)->assertOk()->assertJsonPath('can_review', true);
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'], $com)->assertOk();
    // El comité no edita el diagnóstico: solo da su conformidad o lo devuelve.
    $this->patchJson("/api/v1/records/LBA/baseline_assessments/{$a}", ['title' => 'Otro'], $com)->assertStatus(403);
    $this->postJson("/api/v1/lba/assessments/{$a}/decision", ['decision' => 'return'], $com)->assertStatus(422);
    $this->postJson("/api/v1/lba/assessments/{$a}/decision", ['decision' => 'approve'], $com)->assertOk()->assertJsonPath('data.status', 'approved');
});

it('quien subió el documento del contratista o la evidencia de la acción no se lo aprueba si hay otra persona', function () {
    $c = $this->postJson('/api/v1/records/CTR/contractors', ['ruc' => rucForTests(), 'legal_name' => 'Montajes Dos Ojos SAC', 'risk_level' => 'high'], $this->h)->assertCreated()->json('data.id');
    $doc = $this->postJson('/api/v1/records/CTR/contractor_documents', ['contractor_id' => $c, 'document_kind' => 'plan', 'expires_on' => now()->addYear()->toDateString()], $this->h)->assertCreated()->json('data.id');
    $other = spMember(ESENCIAL_EMAIL, 'sst_manager');
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [ESENCIAL_EMAIL])->id;
    app('auth')->forgetGuards();
    $act = $this->postJson('/api/v1/records/ACR/corrective_actions', ['source_type' => 'other', 'description' => 'Pedido', 'title' => 'Poner baranda',
        'responsible_user_id' => $uid, 'due_on' => now()->addDays(9)->toDateString()], $this->h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/ACR/action_evidences', ['corrective_action_id' => $act, 'evidence_type' => 'photo', 'description' => 'Hecho'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$act}", ['status' => 'pending_verification'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$act}", ['status' => 'verified', 'effectiveness' => 'effective'], $this->h)->assertStatus(409)->assertJsonPath('type', 'second_person');
    $this->postJson("/api/v1/ctr/review/{$doc}", ['decision' => 'approve'], $this->h)->assertStatus(409)->assertJsonPath('type', 'second_person');
    $this->patchJson("/api/v1/records/CTR/contractor_documents/{$doc}", ['status' => 'approved'], $this->h)->assertStatus(409);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/ctr/review/{$doc}", ['decision' => 'approve'], $other)->assertOk();
});
