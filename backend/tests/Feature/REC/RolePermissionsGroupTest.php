<?php

// Permisos por rol según las fichas (14/12): la gerencia aprueba los objetivos SST (M-POL §4 y §9), el trabajador confirma su
// participación en el simulacro y ve su brigada (M-SIM §4), reporta un equipo dañado por su QR si la empresa se lo habilita
// (M-EQE §4) y el administrador de cuenta envía un testimonio de su empresa con consentimiento (M-WEB §4).
//
// role_permissions y site_testimonials están en la conexión 'platform', que no entra en la transacción de la prueba: lo que se
// agrega ahí se borra al final.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $this->cleanup = [];
    Permissions::flush();
});

afterEach(function () {
    foreach ($this->cleanup as $fn) {
        $fn();
    }
    Permissions::flush();   // la caché de permisos es estática: que el rol cambiado no pase a la prueba siguiente
});

/** Cambia el rol del usuario corporativo en Huaylas (dentro de la transacción de la prueba). */
function rpgRole(string $role): void
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update memberships set role_id = (select id from roles where account_id is null and code = ?)
                 where company_id = ? and user_id = (select id from app_auth_lookup_user(?))', [$role, HUAYLAS_ID, CORPORATIVO_EMAIL]);
    Permissions::flush();
}

/** Trabajador de Huaylas con la app activada; devuelve [worker_id, headers, pin]. */
function rpgWorkerApp(string $dni): array
{
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $w = test()->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => 'Rosa', 'paternal_last_name' => 'Prueba'], $h)->assertCreated()->json('data.id');
    $code = test()->postJson("/api/v1/trb/workers/{$w}/app-access", [], $h)->assertCreated()->json('data.code');
    app('auth')->forgetGuards();
    $s = test()->postJson('/api/v1/auth/worker/activate', ['dni' => $dni, 'code' => $code, 'pin' => '482613', 'pin_confirmation' => '482613', 'device_uid' => 'wdev-'.uniqid()])
        ->assertCreated()->json();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);

    return [$w, authHeaders($s['token'], HUAYLAS_ID), '482613'];
}

it('el objetivo lo aprueba la gerencia antes de ponerse en curso', function () {
    $pol = currentPolicy(HUAYLAS_ID);
    $id = $this->postJson('/api/v1/records/POL/sst_objectives', ['year' => (int) date('Y'), 'code' => 'OBJ-'.substr(uniqid(), -5), 'indicator' => 'Accidentes incapacitantes del año', 'title' => 'Reducir accidentes',
        'target_value' => 20, 'unit' => '%'], $this->h)->assertCreated()->assertJsonPath('data.policy_id', $pol)->json('data.id');

    // El Jefe SST no aprueba ni salta la aprobación.
    $this->patchJson("/api/v1/records/POL/sst_objectives/{$id}", ['status' => 'approved'], $this->h)->assertForbidden();
    $this->patchJson("/api/v1/records/POL/sst_objectives/{$id}", ['status' => 'active'], $this->h)->assertStatus(422)->assertJsonValidationErrors('status');

    // La gerencia lo aprueba.
    rpgRole('management');
    $this->patchJson("/api/v1/records/POL/sst_objectives/{$id}", ['status' => 'approved'], $this->h)->assertOk()->assertJsonPath('data.status', 'approved');

    // Aprobado, el área de SST lo pone en curso (con su meta medible).
    rpgRole('sst_manager');
    $this->postJson('/api/v1/records/POL/objective_targets', ['objective_id' => $id, 'period_label' => 'Año', 'target_value' => 20, 'unit' => '%'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/POL/sst_objectives/{$id}", ['status' => 'active'], $this->h)->assertOk()->assertJsonPath('data.status', 'active');
});

it('el trabajador confirma su participación en el simulacro y ve su brigada', function () {
    $other = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '75757576', 'first_name' => 'Luis', 'paternal_last_name' => 'Líder'], $this->h)->assertCreated()->json('data.id');
    [$w, $wh, $pin] = rpgWorkerApp('75757575');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null limit 1', [HUAYLAS_ID])->id;
    $drill = DB::selectOne("insert into drills (company_id, code, title, drill_type, site_id, scheduled_at, status) values (?, 'SIM-T1', 'Simulacro de sismo', 'earthquake', ?, now() + interval '2 days', 'planned') returning id", [HUAYLAS_ID, $site])->id;
    $part = DB::selectOne("insert into drill_participants (company_id, drill_id, worker_id, role) values (?, ?, ?, 'brigadist') returning id", [HUAYLAS_ID, $drill, $w])->id;
    $brig = DB::selectOne("insert into brigades (company_id, site_id, brigade_type, name, leader_worker_id, status) values (?, ?, 'evacuation', 'Brigada de evacuación', ?, 'active') returning id", [HUAYLAS_ID, $site, $other])->id;
    DB::insert("insert into brigade_members (company_id, brigade_id, worker_id, role, status) values (?, ?, ?, 'member', 'active'), (?, ?, ?, 'leader', 'active')",
        [HUAYLAS_ID, $brig, $w, HUAYLAS_ID, $brig, $other]);

    $pending = collect($this->getJson('/api/v1/me/worker/pending', $wh)->assertOk()->json('data'));
    expect($pending->where('kind', 'drill')->pluck('id')->all())->toContain($part);
    $this->getJson("/api/v1/me/worker/items/drill/{$part}", $wh)->assertOk()->assertJsonPath('data.signed', false)->assertJsonPath('data.title', 'Simulacro');
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'drill', 'id' => $part, 'pin' => $pin, 'read_confirmed' => true], $wh)->assertOk();

    $data = $this->getJson('/api/v1/me/worker/emergency', $wh)->assertOk()->json('data');
    expect(collect($data['drills'])->firstWhere('id', $part)['confirmed'])->toBeTrue();
    $b = collect($data['brigades'])->firstWhere('id', $brig);
    expect($b['role'])->toBe('member')->and($b['members'])->toHaveCount(2)->and($b['members'][0]['role'])->toBe('leader');
    expect(collect($this->getJson('/api/v1/me/worker/pending', $wh)->json('data'))->where('kind', 'drill')->count())->toBe(0);
});

it('el trabajador reporta un equipo dañado solo si la empresa se lo habilita', function () {
    [, $wh] = rpgWorkerApp('76767676');
    $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null limit 1', [HUAYLAS_ID])->id;
    $eq = DB::selectOne("insert into emergency_equipment (company_id, code, equipment_type, site_id, location_text, status) values (?, 'EXT-T9', 'fire_extinguisher', ?, 'Pasillo', 'operational') returning id", [HUAYLAS_ID, $site])->id;

    $this->getJson("/api/v1/me/worker/equipment/{$eq}", $wh)->assertStatus(403);

    // El administrador lo habilita (permiso opcional del trabajador; aquí sobre el rol base para la prueba).
    $platform = DB::connection('platform');
    $platform->insert("insert into role_permissions (account_id, role_id, permission_id)
                       select null, r.id, p.id from roles r join permissions p on p.code in ('eqe.emergency_equipment.read', 'eqe.equipment_checks.create')
                        where r.account_id is null and r.code = 'worker' on conflict do nothing");
    $this->cleanup[] = fn () => $platform->delete("delete from role_permissions rp using roles r, permissions p where rp.role_id = r.id and rp.permission_id = p.id
                                                     and r.account_id is null and r.code = 'worker' and rp.account_id is null and p.code in ('eqe.emergency_equipment.read', 'eqe.equipment_checks.create')");
    Permissions::flush();

    $this->getJson("/api/v1/me/worker/equipment/{$eq}", $wh)->assertOk()->assertJsonPath('data.code', 'EXT-T9')->assertJsonPath('data.type', 'Extintor');
    $this->postJson("/api/v1/me/worker/equipment/{$eq}/report", ['damage' => 'not_working', 'description' => 'x'], $wh)->assertStatus(422)->assertJsonValidationErrors('description');
    $chk = $this->postJson("/api/v1/me/worker/equipment/{$eq}/report", ['damage' => 'not_working', 'description' => 'No tiene presión'], $wh)
        ->assertCreated()->assertJsonPath('data.result', 'failed')->json('data.id');

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $e = DB::selectOne('select status, last_maintenance_on from emergency_equipment where id = ?', [$eq]);
    expect($e->status)->toBe('out_of_service')->and($e->last_maintenance_on)->toBeNull();
    expect(DB::selectOne('select check_type, comments from equipment_checks where id = ?', [$chk]))->comments->toContain('No tiene presión');
    expect(DB::selectOne("select count(*) as n from corrective_actions where source_type = 'equipment_check' and source_id = ? and deleted_at is null", [$chk])->n)->toBe(1);
});

it('el administrador de cuenta envía un testimonio con consentimiento y queda por aprobar', function () {
    // El Jefe SST no envía testimonios.
    $this->postJson('/api/v1/me/testimonials', ['author_name' => 'Ana', 'quote' => 'Nos ordenó la gestión de SST.', 'consent' => true], $this->h)->assertForbidden();

    rpgRole('account_admin');
    $this->postJson('/api/v1/me/testimonials', ['author_name' => 'Ana Pérez', 'quote' => 'Nos ordenó la gestión de SST.'], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('consent');
    $id = $this->postJson('/api/v1/me/testimonials', ['author_name' => 'Ana Pérez', 'author_role' => 'Gerente', 'quote' => 'Nos ordenó la gestión de SST.', 'rating' => 5, 'consent' => true], $this->h)
        ->assertCreated()->assertJsonPath('data.status', 'pending_approval')->json('data.id');
    $platform = DB::connection('platform');
    $this->cleanup[] = fn () => $platform->update('update site_testimonials set deleted_at = now() where id = ?', [$id]);

    $t = $platform->selectOne('select status, publication_consent, consent_evidence, company_name, is_example from site_testimonials where id = ?', [$id]);
    expect($t->status)->toBe('pending_approval')->and($t->publication_consent)->toBeTrue()->and($t->is_example)->toBeFalse()
        ->and($t->company_name)->not->toBeEmpty()->and($t->consent_evidence)->toContain('administrador de cuenta');
    expect(collect($this->getJson('/api/v1/me/testimonials', $this->h)->assertOk()->json('data'))->pluck('id')->all())->toContain($id);
});
