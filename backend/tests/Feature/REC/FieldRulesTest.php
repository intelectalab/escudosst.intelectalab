<?php

// Reglas de campo según sus fichas: permisos de trabajo (orden de aprobación, requisitos del ejecutante, cruce de horarios,
// gases, vencimiento), charlas (firma y cierre), ATS (firmado no se edita) e inspecciones (foto del «no cumple» crítico).

use App\Modules\NOT\SstAlerts;
use App\Modules\TRB\WorkerRequirements;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $this->site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
});

function frWorker(string $dni, string $name): string
{
    return test()->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => $name, 'paternal_last_name' => 'Campo'], test()->h)->assertCreated()->json('data.id');
}

function frPermitType(bool $gas = false, int $steps = 1): string
{
    $chain = array_map(fn ($i) => ['step' => $i, 'role' => 'sst_supervisor'], range(1, $steps));

    return DB::selectOne(
        "insert into permit_types (company_id, code, name, category, validity_hours, requires_fitness, requires_sctr, requires_ats, requires_gas_test, checklist, approval_chain)
         values (?, ?, 'Espacio confinado prueba', 'confined_space', 8, false, false, false, ?, '[]'::jsonb, ?::jsonb) returning id",
        [HUAYLAS_ID, 'FR-'.substr(uniqid(), -6), $gas ? 'true' : 'false', json_encode($chain)]
    )->id;
}

function frPermit(string $type, string $site, string $leader, string $from): TestResponse
{
    return test()->postJson('/api/v1/records/PTR/work_permits', ['permit_type_id' => $type, 'site_id' => $site, 'work_description' => 'Limpieza de tanque',
        'executor_leader_worker_id' => $leader, 'crew' => [['worker_id' => $leader, 'role' => 'leader']], 'valid_from' => $from], test()->h);
}

it('el permiso: pasos en orden, sin cruce de horarios, requisitos del ejecutante, gases en rango y vencimiento', function () {
    $type = frPermitType(true, 2);
    $leader = frWorker('62626201', 'Lider');
    $id = frPermit($type, $this->site, $leader, now()->addHour()->toIso8601String())->assertCreated()->json('data.id');
    // RN-PTR-01 se prueba en PEN/Grupo2CampoTest: aquí el ejecutante cumple sus requisitos al enviar.
    app()->instance(WorkerRequirements::class, new class extends WorkerRequirements
    {
        public function __construct() {}

        public function evaluate(array $ids): array
        {
            return [];
        }
    });
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'pending_approval'], $this->h)->assertOk()->assertJsonPath('data.status', 'pending_approval');
    app()->forgetInstance(WorkerRequirements::class);

    // RN-PTR-09: el mismo líder no entra a otro permiso en el mismo horario.
    frPermit($type, $this->site, $leader, now()->addHours(2)->toIso8601String())->assertStatus(422)->assertJsonValidationErrors('crew');

    // RN-PTR-04: no se aprueba el paso 2 antes del 1, y quien firmó un paso no firma el otro.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    // Lo solicitó otra persona (quien solicita no aprueba).
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    DB::update('update work_permits set requested_by = (select id from users where id <> ? and deleted_at is null order by created_at limit 1) where id = ?', [$me, $id]);
    $steps = collect(DB::select('select id, step_order from permit_approvals where work_permit_id = ?', [$id]))->mapWithKeys(fn ($r) => [$r->step_order => ['id' => $r->id]]);
    $this->patchJson("/api/v1/records/PTR/permit_approvals/{$steps[2]['id']}", ['decision' => 'approved'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.decision.0', fn ($m) => str_contains($m, 'paso anterior'));
    $this->patchJson("/api/v1/records/PTR/permit_approvals/{$steps[1]['id']}", ['decision' => 'approved'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/PTR/permit_approvals/{$steps[2]['id']}", ['decision' => 'approved'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.decision.0', fn ($m) => str_contains($m, 'otro paso'));

    // RN-PTR-01: con las aprobaciones completas, el líder sin requisitos SST (inducción, SCTR…) no deja aprobar.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update permit_approvals set decision = 'approved', approver_user_id = coalesce(approver_user_id, ?), decided_at = now() where work_permit_id = ?", [$me, $id]);
    // RN-PTR-03 / criterio 3: sin medición de gases (o fuera de rango) no se aprueba.
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'approved'], $this->h)->assertStatus(422)->assertJsonValidationErrors('gas_measurements');
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'approved', 'gas_measurements' => ['o2' => 17.0, 'lel' => 0, 'co' => 3, 'h2s' => 0]], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('gas_measurements');
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'approved', 'gas_measurements' => ['o2' => 20.9, 'lel' => 0, 'co' => 3, 'h2s' => 0]], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'no cumplen sus requisitos'));
    // RN-PTR-05: la vigencia no puede pasar las horas máximas del tipo.
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['valid_until' => now()->addDays(5)->toIso8601String()], $this->h)->assertStatus(422)->assertJsonValidationErrors('valid_until');

    // RN-PTR-03: aprobado, no se inicia con oxígeno bajo.
    // RN-PTR-07: con su ATS firmado.
    $ats = DB::selectOne("insert into ats_forms (company_id, task, site_id, performed_on, status) values (?, 'Limpieza de tanque', ?, current_date, 'signed_by_team') returning id", [HUAYLAS_ID, $this->site])->id;
    DB::update("update work_permits set status = 'approved', valid_from = now() - interval '1 minute', ats_form_id = ? where id = ?", [$ats, $id]);
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'active', 'gas_measurements' => ['o2' => 18.2, 'lel' => 0, 'co' => 3, 'h2s' => 0]], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.gas_measurements.0', fn ($m) => str_contains($m, 'oxígeno'));
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'active', 'gas_measurements' => ['o2' => 20.9, 'lel' => 0, 'co' => 3, 'h2s' => 0]], $this->h)->assertOk();

    // RN-PTR-05: un permiso aprobado cuyo horario terminó sin iniciarse queda vencido.
    $other = frPermit($type, $this->site, frWorker('62626202', 'Otro'), now()->addDays(3)->toIso8601String())->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update work_permits set status = 'approved', valid_from = now() - interval '10 hours', valid_until = now() - interval '2 hours' where id = ?", [$other]);
    app(SstAlerts::class)->refreshStatuses(DB::connection());
    expect(DB::selectOne('select status from work_permits where id = ?', [$other])->status)->toBe('expired');
});

it('la charla se cierra con una firma y ya realizada no cambia', function () {
    $talk = $this->postJson('/api/v1/records/CH5/safety_talks', ['topic' => 'Orden y limpieza', 'talk_on' => now()->toDateString(), 'site_id' => $this->site], $this->h)
        ->assertCreated()->json('data.id');
    $w = frWorker('62626203', 'Asistente');
    $this->postJson('/api/v1/records/CH5/talk_attendances', ['safety_talk_id' => $talk, 'worker_id' => $w, 'method' => 'signature'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/CH5/safety_talks/{$talk}", ['status' => 'closed'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'firmó'));
    // Una lista sin firma no basta (RN-CH5-01); quien marca su asistencia con el QR sí cuenta.
    $this->postJson('/api/v1/records/CH5/talk_attendances', ['safety_talk_id' => $talk, 'worker_id' => frWorker('62626204', 'Lista'), 'method' => 'list'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/CH5/safety_talks/{$talk}", ['status' => 'closed'], $this->h)->assertStatus(422);
    $this->postJson('/api/v1/records/CH5/talk_attendances', ['safety_talk_id' => $talk, 'worker_id' => frWorker('62626206', 'Qr'), 'method' => 'qr_scan'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/CH5/safety_talks/{$talk}", ['status' => 'closed'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/CH5/safety_talks/{$talk}", ['topic' => 'Otro tema'], $this->h)->assertStatus(409);
    $this->postJson('/api/v1/records/CH5/talk_attendances', ['safety_talk_id' => $talk, 'worker_id' => frWorker('62626205', 'Tarde'), 'method' => 'list'], $this->h)->assertStatus(409);
});

it('el ATS pide supervisor para firmarse y firmado no cambia sus pasos', function () {
    $ats = $this->postJson('/api/v1/records/ATS/ats_forms', ['task' => 'Cambio de bomba', 'site_id' => $this->site, 'performed_on' => now()->toDateString()], $this->h)
        ->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/ATS/ats_steps', ['ats_form_id' => $ats, 'step_number' => 1, 'description' => 'Bloquear energía', 'hazards' => 'Energía eléctrica', 'controls' => 'LOTO'], $this->h)
        ->assertCreated();
    $this->postJson('/api/v1/records/ATS/ats_participants', ['ats_form_id' => $ats, 'worker_id' => frWorker('62626206', 'Ejecutante'), 'role' => 'executor'], $this->h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update ats_participants set signed_at = now() where ats_form_id = ?', [$ats]);
    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'signed_by_team'], $this->h)->assertStatus(422)->assertJsonValidationErrors('supervisor_user_id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update ats_forms set status = 'signed_by_team' where id = ?", [$ats]);
    $this->postJson('/api/v1/records/ATS/ats_steps', ['ats_form_id' => $ats, 'step_number' => 2, 'description' => 'Retirar bomba', 'hazards' => 'Carga', 'controls' => 'Tecle'], $this->h)
        ->assertStatus(409);
    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['task' => 'Otra tarea'], $this->h)->assertStatus(409);
});

it('un «no cumple» crítico avisa al guardarse, pide foto y al finalizar no repite el aviso', function () {
    $tpl = DB::selectOne("insert into inspection_templates (company_id, code, name, inspection_type) values (?, ?, 'Extintores prueba', 'emergency_equipment') returning id",
        [HUAYLAS_ID, 'FR-'.substr(uniqid(), -6)])->id;
    $item = DB::selectOne("insert into inspection_template_items (company_id, template_id, item_code, question, answer_type, is_critical) values (?, ?, 'E1', '¿Extintor cargado?', 'yes_no_na', true) returning id",
        [HUAYLAS_ID, $tpl])->id;
    $ins = $this->postJson('/api/v1/records/INS/inspections', ['title' => 'Extintores planta', 'inspection_type' => 'emergency_equipment', 'site_id' => $this->site, 'template_id' => $tpl], $this->h)
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/ins/inspections/{$ins}/answers", ['answers' => [['item_id' => $item, 'answer' => 'no']]], $this->h)->assertOk();
    // RN-INS-03: el aviso sale al guardar el ítem, sin esperar a finalizar.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $sent = (int) DB::selectOne("select count(*) as n from notifications where event_code = 'ins.critical' and subject_id = ?", [$ins])->n;
    expect($sent)->toBeGreaterThan(0);
    $this->postJson("/api/v1/ins/inspections/{$ins}/finish", [], $this->h)->assertStatus(422)->assertJsonPath('title', 'Falta la foto');

    $photo = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('extintor.jpg'), 'module' => 'INS'], $this->h + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/ins/inspections/{$ins}/answers", ['answers' => [['item_id' => $item, 'answer' => 'no', 'photo_file_id' => $photo]]], $this->h)->assertOk();
    $this->postJson("/api/v1/ins/inspections/{$ins}/finish", [], $this->h)->assertOk()->assertJsonPath('data.critical', true);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect((int) DB::selectOne("select count(*) as n from notifications where event_code = 'ins.critical' and subject_id = ?", [$ins])->n)->toBe($sent);
});

it('quien firma el ATS después de la hora de inicio del trabajo queda con firma tardía (RN-ATS-02)', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $ats = DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, started_at, status) values (?, ?, 'Cambio de luminarias', ?, current_date, now() - interval '1 hour', 'draft') returning id",
        [HUAYLAS_ID, 'ATS-LATE-'.random_int(1000, 999999), $this->site])->id;
    DB::select("select set_config('app.company_id', '', false)");
    $p = $this->postJson('/api/v1/records/ATS/ats_participants', ['ats_form_id' => $ats, 'worker_id' => frWorker('62626291', 'Tardío'), 'role' => 'executor'], $this->h)
        ->assertCreated()->json('data.id');
    // Decisión 22/12: la firma del trabajador no se pone a mano; firma con la firma asistida (trazo) de «Firmas del equipo».
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'image' => $png], $this->h)->assertCreated();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select late_signature from ats_participants where id = ?', [$p])->late_signature)->toBeTrue();
});
