<?php

// Revisión completa del 11/12, grupo 5: aprobar exige el permiso «approve» (M-PET, M-INV, M-MOC, M-MAG), la gerencia aprueba
// ampliaciones de plazo (M-ACR RN-ACR-06), el PASST sin comité lleva la firma del supervisor (M-PAS §4), permisos que las
// fichas dan a cada rol y lo que Soporte puede cambiar en el sitio web (docs/05 §4.10 y §4.11).

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    // Devuelve los permisos de plantilla que la prueba cambió (se cambian con la conexión dueña, fuera de la transacción).
    foreach (array_reverse($GLOBALS['g5_perm_undo'] ?? []) as [$role, $code, $grant]) {
        g5Perm($role, $code, ! $grant, false);
    }
    $GLOBALS['g5_perm_undo'] = [];
    Permissions::flush();
});

/** Quita (o devuelve) un permiso al rol de plantilla dentro de la transacción de la prueba. */
function g5Perm(string $role, string $code, bool $grant, bool $remember = true): void
{
    $db = DB::connection('platform');
    if ($remember) {
        $GLOBALS['g5_perm_undo'][] = [$role, $code, $grant];
    }
    if ($grant) {
        $db->insert('insert into role_permissions (account_id, role_id, permission_id) select null, r.id, p.id from roles r join permissions p on p.code = ?
                     where r.account_id is null and r.code = ? on conflict do nothing', [$code, $role]);
    } else {
        $db->delete('delete from role_permissions rp using roles r, permissions p where rp.role_id = r.id and rp.permission_id = p.id
                      and r.account_id is null and r.code = ? and p.code = ?', [$role, $code]);
    }
    Permissions::flush();
}

it('las fichas dan a cada rol los permisos que faltaban', function () {
    $has = fn (string $role, string $code) => (bool) DB::connection('platform')->selectOne('select 1 as ok from role_permissions rp join roles r on r.id = rp.role_id
        join permissions p on p.id = rp.permission_id where rp.account_id is null and r.account_id is null and r.code = ? and p.code = ?', [$role, $code]);
    expect($has('area_lead', 'pas.activity_executions.create'))->toBeTrue()
        ->and($has('occupational_doctor', 'acc.sst_events.update'))->toBeTrue()
        ->and($has('management', 'acr.corrective_actions.approve'))->toBeTrue()
        ->and($has('sst_manager', 'mag.measurements.approve'))->toBeTrue()
        ->and($has('hr', 'emo.medical_exam_orders.create'))->toBeTrue()
        ->and($has('health_staff', 'vmd.surveillance_cases.read'))->toBeTrue()
        ->and($has('committee_member', 'lba.baseline_assessments.approve'))->toBeTrue()
        // docs/05 §4.5: el auditor externo sigue en solo lectura.
        ->and($has('external_auditor', 'aui.audit_findings.create'))->toBeFalse();
});

it('sin el permiso de aprobar no se aprueba una medición ni un PETS; el estado se ve pero no se elige', function () {
    g5Perm('sst_manager', 'mag.measurements.approve', false);
    $m = collect($this->getJson('/api/v1/records/MAG', $this->h)->assertOk()->json('resources'))->firstWhere('table', 'measurements');
    $opt = collect(collect($m['fields'])->firstWhere('name', 'status')['options'])->firstWhere('value', 'approved');
    expect($m['can']['approve'])->toBeFalse()->and($opt['disabled'])->toBeTrue();

    // El PETS: sin «pet.procedure_versions.approve» la versión no se aprueba (RN-PET-02), aunque se pueda editar.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'PET' and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    g5Perm('sst_manager', 'pet.procedure_versions.approve', false);
    $proc = $this->postJson('/api/v1/records/PET/procedures', ['code' => 'PETS-G5'.substr(uniqid(), -4), 'title' => 'Cambio de luminaria', 'procedure_type' => 'pets'], $this->h)
        ->assertCreated()->json('data.id');
    $v = $this->postJson('/api/v1/records/PET/procedure_versions', ['procedure_id' => $proc], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/PET/procedure_versions/{$v}", ['status' => 'approved'], $this->h)
        ->assertForbidden()->assertJsonPath('detail', fn ($d) => str_contains($d, 'no aprueba'));
});

it('pasado el límite, la ampliación de plazo la aprueba quien tiene acr.corrective_actions.approve', function () {
    $me = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $id = $this->postJson('/api/v1/records/ACR/corrective_actions', ['title' => 'Señalizar zona G5', 'source_type' => 'other', 'description' => 'Recorrido',
        'responsible_user_id' => $me, 'due_on' => now()->addDays(10)->toDateString()], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$id}", ['due_on' => now()->addDays(20)->toDateString(), 'extension_reason' => 'Demora'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$id}", ['due_on' => now()->addDays(30)->toDateString(), 'extension_reason' => 'Otra demora'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.due_on.0', fn ($m) => str_contains($m, 'gerencia'));

    g5Perm('sst_manager', 'acr.corrective_actions.approve', true);
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$id}", ['due_on' => now()->addDays(30)->toDateString(), 'extension_reason' => 'Otra demora'], $this->h)->assertOk();

    // Con solo «aprobar» (sin editar) únicamente se cambia la fecha meta.
    g5Perm('sst_manager', 'acr.corrective_actions.update', false);
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$id}", ['title' => 'Otro título'], $this->h)->assertForbidden();
});

it('sin comité, el PASST no se aprueba sin la firma del supervisor', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update companies set sst_model = 'supervisor' where id = ?", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    $p = $this->postJson('/api/v1/records/PAS/annual_programs', ['year' => 2031, 'title' => 'PASST G5'], $this->h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/PAS/program_activities', ['program_id' => $p, 'code' => 'A1', 'title' => 'Inspecciones', 'activity_type' => 'inspection',
        'goal_quantity' => 2, 'planned_months' => [3, 9]], $this->h)->assertCreated();
    linkProgramObjective($p, HUAYLAS_ID);
    DB::select("select set_config('app.company_id', '', false)");
    $this->patchJson("/api/v1/records/PAS/annual_programs/{$p}", ['status' => 'approved'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'Supervisor SST'));
});

it('Soporte prepara en el sitio web, pero no publica, no responde reclamos ni cambia ajustes', function () {
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$admin]);
    app('auth')->forgetGuards();
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $any = '00000000-0000-0000-0000-000000000001';

    $this->getJson('/api/v1/internal/site/settings', $h)->assertForbidden();
    $this->patchJson('/api/v1/internal/site/settings', ['company_name' => 'Cambio de soporte'], $h)->assertForbidden();
    $this->putJson('/api/v1/internal/site/menu', [], $h)->assertForbidden();
    $this->postJson('/api/v1/internal/site/pages', [], $h)->assertForbidden();
    $this->postJson("/api/v1/internal/site/complaints/{$any}/actions", ['action' => 'answer'], $h)->assertForbidden();
    $this->postJson("/api/v1/internal/site/complaints/{$any}/actions", ['action' => 'close'], $h)->assertForbidden();
    // Lo que sí puede (llega al controlador: 404 o 422, no 403).
    expect($this->postJson("/api/v1/internal/site/complaints/{$any}/actions", ['action' => 'note', 'text' => 'Nota'], $h)->status())->not->toBe(403);

    $t = ['author_name' => 'Ana Soporte', 'quote' => 'Muy útil para el comité.', 'sort_order' => 1, 'publication_consent' => true, 'consent_evidence' => 'Correo del autor'];
    $this->postJson('/api/v1/internal/site/testimonials', $t + ['status' => 'approved'], $h)->assertForbidden();
    $id = $this->postJson('/api/v1/internal/site/testimonials', $t + ['status' => 'draft'], $h)->assertCreated()->json('data.id');
    DB::connection('platform')->update("update site_testimonials set deleted_at = now(), status = 'withdrawn' where id = ?", [$id]);
});

it('la línea base y el mapa de riesgos se aprueban con su permiso; sin él, el Jefe SST no los aprueba', function () {
    $has = fn (string $role, string $code) => (bool) DB::connection('platform')->selectOne('select 1 as ok from role_permissions rp join roles r on r.id = rp.role_id
        join permissions p on p.id = rp.permission_id where r.account_id is null and r.code = ? and p.code = ?', [$role, $code]);
    expect($has('sst_supervisor', 'lba.baseline_assessments.approve'))->toBeTrue()
        ->and($has('sst_manager', 'map.risk_maps.approve'))->toBeTrue();
    g5Perm('sst_manager', 'map.risk_maps.approve', false);
    $m = collect($this->getJson('/api/v1/records/MAP', $this->h)->assertOk()->json('resources'))->firstWhere('table', 'risk_maps');
    $opt = collect(collect($m['fields'])->firstWhere('name', 'status')['options'])->firstWhere('value', 'approved');
    expect($m['can']['approve'])->toBeFalse()->and($opt['disabled'])->toBeTrue();
});

it('un «no permitido» por rol nombra el rol que hace la acción y el rol propio', function () {
    g5Perm('sst_manager', 'mag.measurements.create', false);
    $this->postJson('/api/v1/records/MAG/measurements', ['value' => 1], $this->h)->assertForbidden()
        ->assertJsonPath('detail', fn ($d) => str_contains($d, 'Esto lo registra el rol «') && str_contains($d, 'Tu rol es «'))
        ->assertJsonPath('allowed_roles', fn ($r) => $r !== [] && ! in_array('Jefe SST / Responsable del SG-SST', $r, true));
    // Si el motivo no es el rol (portal del contratista), no se agrega.
    $this->getJson('/api/v1/ctr/portal', $this->h)->assertForbidden()->assertJsonMissingPath('allowed_roles');
});
