<?php

// Pendientes de código, grupo 2 (operación en campo): PETAR con «requisitos verificados» y «bloqueado», requisitos y gases del
// tipo de permiso, firma de cada aprobación; PETS aprobado inmutable y nueva versión; observación enviada que no vuelve a borrador;
// ATS del día, cobertura SCTR por trabajador, tendencias OBS en Excel, brigadas obligatorias y plazos del extintor por agente.

use App\Core\Auth\Permissions;
use App\Modules\TRB\WorkerRequirements;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    $this->other = DB::connection('platform')->selectOne('select id from users where id <> ? and deleted_at is null order by created_at limit 1', [$this->me])->id;
    $this->site = pen2As(fn () => DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id);
});

afterEach(function () {
    app('auth')->forgetGuards();
    Permissions::flush();
    DB::select("select set_config('app.company_id', '', false)");
});

function pen2As(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function pen2Permit($test, string $status, string $leader, ?string $gasRanges = null): string
{
    return pen2As(function () use ($test, $status, $leader, $gasRanges) {
        $type = DB::selectOne("insert into permit_types (company_id, code, name, category, validity_hours, requires_ats, requires_gas_test, checklist, approval_chain, gas_ranges)
                               values (?, ?, 'Tipo G2', 'confined_space', 8, false, true, '[]'::jsonb, '[]'::jsonb, ?::jsonb) returning id",
            [HUAYLAS_ID, 'G2-'.substr(uniqid(), -6), $gasRanges])->id;

        return DB::selectOne("insert into work_permits (company_id, code, permit_type_id, site_id, work_description, valid_from, valid_until, status, requested_by,
                                   executor_leader_worker_id, crew)
                               values (?, ?, ?, ?, 'Limpieza de tanque', now() - interval '1 minute', now() + interval '6 hours', ?, ?, ?, ?::jsonb) returning id",
            [HUAYLAS_ID, 'PTR-G2-'.substr(uniqid(), -6), $type, $test->site, $status, $test->other, $leader, json_encode([['worker_id' => $leader, 'role' => 'leader']])])->id;
    });
}

function pen2Worker($test, string $dni): string
{
    return $test->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => 'Campo', 'paternal_last_name' => 'Grupo'], $test->h)->assertCreated()->json('data.id');
}

it('el PETAR queda «bloqueado» con el motivo si el ejecutante no cumple, y «requisitos verificados» si cumple', function () {
    $id = pen2Permit($this, 'draft', pen2Worker($this, '64646401'));
    $r = $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'pending_approval'], $this->h)->assertOk();
    expect($r->json('data.status'))->toBe('blocked')->and((string) $r->json('data.blocked_reason'))->toContain('Campo');

    app()->instance(WorkerRequirements::class, new class extends WorkerRequirements
    {
        public function __construct() {}

        public function evaluate(array $ids): array
        {
            return [];
        }
    });
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'checks_passed'], $this->h)->assertOk()->assertJsonPath('data.status', 'checks_passed');
});

it('los gases se comparan con los rangos propios del tipo y cada aprobación queda firmada', function () {
    app()->instance(WorkerRequirements::class, new class extends WorkerRequirements
    {
        public function __construct() {}

        public function evaluate(array $ids): array
        {
            return [];
        }
    });
    $id = pen2Permit($this, 'pending_approval', pen2Worker($this, '64646402'), json_encode(['lel_max_pct' => 5]));
    $step = pen2As(fn () => DB::selectOne("insert into permit_approvals (company_id, work_permit_id, step_order, approver_role, decision) values (?, ?, 1, 'sst_manager', 'pending') returning id",
        [HUAYLAS_ID, $id])->id);
    $this->patchJson("/api/v1/records/PTR/permit_approvals/{$step}", ['decision' => 'approved'], $this->h)->assertOk();
    expect(pen2As(fn () => DB::selectOne('select signature_id from permit_approvals where id = ?', [$step])->signature_id))->not->toBeNull();

    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'approved', 'gas_measurements' => ['o2' => 20.9, 'lel' => 6, 'co' => 0, 'h2s' => 0]], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.gas_measurements.0', fn ($m) => str_contains($m, 'LEL'));
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'approved', 'gas_measurements' => ['o2' => 20.9, 'lel' => 4, 'co' => 0, 'h2s' => 0]], $this->h)
        ->assertOk()->assertJsonPath('data.status', 'approved');
});

it('la versión aprobada del PETS no cambia ni vuelve a borrador, y «editar» crea una nueva versión con sus pasos', function () {
    $proc = $this->postJson('/api/v1/records/PET/procedures', ['code' => 'PETS-G2-'.substr(uniqid(), -5), 'title' => 'Trabajo en altura G2'], $this->h)->assertCreated()->json('data.id');
    $v = pen2As(fn () => DB::selectOne("insert into procedure_versions (company_id, procedure_id, version_number, content_html, steps, required_ppe, status)
                                       values (?, ?, 1, '<p>Contenido</p>', ?::jsonb, '[\"Casco\"]'::jsonb, 'approved') returning id",
        [HUAYLAS_ID, $proc, json_encode([['step' => 'Revisar el arnés', 'risk' => 'Caída', 'control' => 'Arnés certificado', 'significant' => true]])])->id);
    $this->patchJson("/api/v1/records/PET/procedure_versions/{$v}", ['status' => 'draft'], $this->h)->assertStatus(422);
    $this->patchJson("/api/v1/records/PET/procedure_versions/{$v}", ['content_html' => '<p>Otro</p>'], $this->h)->assertStatus(409);

    $new = $this->postJson("/api/v1/pet/versions/{$v}/new-version", [], $this->h)->assertCreated()->json('data.id');
    $row = pen2As(fn () => DB::selectOne('select status, version_number, steps, required_ppe from procedure_versions where id = ?', [$new]));
    expect($row->status)->toBe('draft')->and((int) $row->version_number)->toBe(2)
        ->and(json_decode($row->steps, true)[0]['step'])->toBe('Revisar el arnés')->and(json_decode($row->required_ppe, true))->toBe(['Casco']);
    $this->putJson("/api/v1/pet/versions/{$new}/steps", ['steps' => [['step' => 'Paso nuevo', 'risk' => '', 'control' => '', 'significant' => false]], 'required_ppe' => ['Casco', 'Arnés']], $this->h)
        ->assertOk()->assertJsonPath('data.required_ppe', ['Casco', 'Arnés']);
});

it('la observación enviada no vuelve a borrador', function () {
    $o = $this->postJson('/api/v1/records/OBS/behavior_observations', ['observed_on' => now()->toDateString(), 'site_id' => $this->site], $this->h)->assertCreated()->json('data.id');
    pen2As(fn () => DB::update("update behavior_observations set status = 'submitted' where id = ?", [$o]));
    $this->patchJson("/api/v1/records/OBS/behavior_observations/{$o}", ['status' => 'draft'], $this->h)->assertStatus(422);
});

it('responde el ATS del día, la cobertura SCTR, las tendencias OBS en Excel y las brigadas obligatorias', function () {
    $this->getJson('/api/v1/ats/day?date='.now('America/Lima')->toDateString(), $this->h)->assertOk()->assertJsonStructure(['data' => ['date', 'areas']]);
    $this->getJson('/api/v1/sct/coverage', $this->h)->assertOk()->assertJsonStructure(['data' => ['rows', 'missing']]);
    $this->get('/api/v1/obs/trends.xlsx?year='.date('Y'), $this->h)->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $this->getJson('/api/v1/sim/brigade-coverage', $this->h)->assertOk()->assertJsonPath('data.types', []);
});

it('la recarga del extintor usa el plazo de su agente', function () {
    pen2As(fn () => DB::insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from, to_confirm)
                               values (?, 'extinguisher_recharge_months.co2', '6', 'months', 'Prueba', '2000-01-01', false)", [HUAYLAS_ID]));
    $e = $this->postJson('/api/v1/records/EQE/emergency_equipment', ['code' => 'EXT-G2-'.substr(uniqid(), -5), 'equipment_type' => 'fire_extinguisher', 'site_id' => $this->site,
        'extinguisher_agent' => 'co2', 'last_recharge_on' => '2026-01-10'], $this->h)->assertCreated()->json('data');
    expect(substr((string) $e['next_recharge_on'], 0, 10))->toBe('2026-07-10');
});
