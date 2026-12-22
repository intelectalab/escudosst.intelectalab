<?php

// Revisión de seguridad (21/12): un médico limitado a una sede (membership_scopes «site») no ve ni toca los datos
// clínicos (EMO, VMD, DES) de trabajadores de otra sede. Fuera de su alcance responde 404, como si no existiera.

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use Illuminate\Support\Facades\DB;

function mssDb(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('medical')->beginTransaction();
    // El usuario Esencial atiende como médico ocupacional de Huaylas (solo durante la prueba).
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    $this->ms = mssDb(function () use ($uid) {
        $role = DB::selectOne("select id from roles where account_id is null and code = 'occupational_doctor'")->id;

        return DB::selectOne("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now()) returning id", [HUAYLAS_ID, $uid, $role])->id;
    });
    $this->sites = mssDb(fn () => [
        'a' => DB::selectOne("insert into sites (company_id, code, name) values (?, 'MSS-A', 'Sede Médica A') returning id", [HUAYLAS_ID])->id,
        'b' => DB::selectOne("insert into sites (company_id, code, name) values (?, 'MSS-B', 'Sede Médica B') returning id", [HUAYLAS_ID])->id,
    ]);
});

afterEach(function () {
    DB::connection('medical')->rollBack();
    Scope::flush();
    Permissions::flush();
});

it('el médico con alcance de una sede no ve los exámenes, la historia ni los casos de trabajadores de otra sede', function () {
    $sst = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $wa = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '71717171', 'first_name' => 'Ana', 'paternal_last_name' => 'Sede', 'current_site_id' => $this->sites['a']], $sst)
        ->assertCreated()->json('data.id');
    $wb = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '72727272', 'first_name' => 'Beto', 'paternal_last_name' => 'Otra', 'current_site_id' => $this->sites['b']], $sst)
        ->assertCreated()->json('data.id');
    $oa = emoOrderScope($wa);
    $ob = emoOrderScope($wb);

    $doc = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
    $m = $doc + ['X-Medical-Reauth' => medReauth('/api/v1/emo/reauth', $doc, ESENCIAL_EMAIL)->assertOk()->json('data.reauth_id')];
    $body = ['exam_on' => now()->toDateString(), 'examining_doctor_name' => 'Dra. Salud', 'examining_doctor_cmp' => '12345',
        'results' => [['exam' => 'Audiometría', 'result' => 'Normal']], 'fitness_result' => 'fit', 'fitness_valid_until' => now()->addMonths(6)->toDateString()];
    // Sin alcance (toda la empresa) registra los dos.
    $this->putJson("/api/v1/emo/orders/{$oa}/clinical", $body, $m)->assertCreated();
    $exB = $this->putJson("/api/v1/emo/orders/{$ob}/clinical", $body, $m)->assertCreated()->json('data.id');
    expect(collect($this->getJson('/api/v1/medical/medical-exams', $m)->assertOk()->json('data'))->pluck('worker_id')->all())->toContain($wa, $wb);

    // Desde ahora el médico atiende solo la sede A.
    mssDb(fn () => DB::insert("insert into membership_scopes (company_id, membership_id, scope_type, site_id) values (?, ?, 'site', ?)", [HUAYLAS_ID, $this->ms, $this->sites['a']]));
    Scope::flush();

    $list = collect($this->getJson('/api/v1/medical/medical-exams', $m)->assertOk()->json('data'))->pluck('worker_id')->unique()->values()->all();
    expect($list)->toContain($wa)->not->toContain($wb);
    $this->getJson("/api/v1/medical/medical-exams/{$exB}", $m)->assertNotFound();
    $this->getJson("/api/v1/emo/orders/{$ob}/clinical", $m)->assertNotFound();
    $this->putJson("/api/v1/emo/orders/{$ob}/clinical", $body, $m)->assertNotFound();
    $this->getJson("/api/v1/emo/workers/{$wb}/history", $m)->assertNotFound();
    $this->getJson("/api/v1/emo/workers/{$wa}/history", $m)->assertOk();
    $this->getJson("/api/v1/emo/orders/{$oa}/clinical", $m)->assertOk();

});

function emoOrderScope(string $workerId): string
{
    return mssDb(fn () => DB::selectOne("insert into medical_exam_orders (company_id, worker_id, exam_type, clinic_name, scheduled_at, status) values (?, ?, 'periodic', 'Clínica Andina', now(), 'attended') returning id",
        [HUAYLAS_ID, $workerId])->id);
}
