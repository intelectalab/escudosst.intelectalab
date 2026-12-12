<?php

// Panel del Dueño › Roles de las empresas (M-USR): el Dueño define los permisos predeterminados de cada rol base para
// todas las empresas; las reglas médicas, la del auditor externo y la del administrador no se saltan, y al quitar un
// permiso del rol base se quita de los roles personalizados que derivan de él.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->o = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->undo = [];
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $p = DB::connection('platform');
    foreach ($this->undo as [$role, $codes]) {
        $p->delete('delete from role_permissions rp using roles r where rp.role_id = r.id and r.account_id is null and r.code = ?', [$role]);
        $p->insert('insert into role_permissions (account_id, role_id, permission_id) select null, r.id, pe.id from roles r join permissions pe on pe.code = any(?::text[])
                     where r.account_id is null and r.code = ?', ['{'.implode(',', $codes).'}', $role]);
    }
});

function rtBase(array $data, string $code): array
{
    return collect($data['roles'])->firstWhere('code', $code);
}

it('el Dueño ve los roles base con sus permisos y el catálogo, y cambia los predeterminados con motivo', function () {
    $data = $this->getJson('/api/v1/internal/catalogs/company-roles', $this->o)->assertOk()->json('data');
    $hr = rtBase($data, 'hr');
    expect($data['can_edit'])->toBeTrue()->and($data['modules'])->not->toBeEmpty()->and($hr['permissions'])->not->toBeEmpty();
    $this->undo[] = ['hr', $hr['permissions']];

    $new = array_values(array_diff($hr['permissions'], ['trb.workers.update']));
    $new[] = 'ins.inspections.read';
    $this->putJson('/api/v1/internal/catalogs/company-roles/hr', ['permissions' => $new], $this->o)->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->putJson('/api/v1/internal/catalogs/company-roles/hr', ['permissions' => $new, 'reason' => 'Ajuste pedido por los clientes'], $this->o)->assertOk()
        ->assertJsonPath('data.removed', in_array('trb.workers.update', $hr['permissions'], true) ? 1 : 0)
        ->assertJsonPath('data.added', in_array('ins.inspections.read', $hr['permissions'], true) ? 0 : 1);

    $after = rtBase($this->getJson('/api/v1/internal/catalogs/company-roles', $this->o)->json('data'), 'hr');
    expect($after['permissions'])->toContain('ins.inspections.read')->not->toContain('trb.workers.update');
    expect(DB::connection('platform')->selectOne("select reason from audit_logs where action = 'base_role_permissions_updated' order by occurred_at desc limit 1")->reason)
        ->toBe('Ajuste pedido por los clientes');
});

it('no deja dar datos médicos a un rol no médico, más que lectura al auditor externo ni quitarle Usuarios al administrador', function () {
    $data = $this->getJson('/api/v1/internal/catalogs/company-roles', $this->o)->json('data');
    $medical = collect($data['modules'])->flatMap(fn ($m) => $m['permissions'])->firstWhere('is_medical', true)['code'];
    $hr = rtBase($data, 'hr')['permissions'];
    $this->putJson('/api/v1/internal/catalogs/company-roles/hr', ['permissions' => [...$hr, $medical], 'reason' => 'Prueba de la regla'], $this->o)
        ->assertStatus(422)->assertJsonPath('detail', fn ($d) => str_contains($d, 'datos médicos'));
    $aud = rtBase($data, 'external_auditor')['permissions'];
    $this->putJson('/api/v1/internal/catalogs/company-roles/external_auditor', ['permissions' => [...$aud, 'aui.audits.update'], 'reason' => 'Prueba de la regla'], $this->o)
        ->assertStatus(422)->assertJsonPath('detail', fn ($d) => str_contains($d, 'solo ve y exporta'));
    $adm = rtBase($data, 'account_admin')['permissions'];
    $this->putJson('/api/v1/internal/catalogs/company-roles/account_admin', ['permissions' => array_values(array_filter($adm, fn ($c) => ! str_starts_with($c, 'usr.'))), 'reason' => 'Prueba de la regla'], $this->o)
        ->assertStatus(422)->assertJsonPath('detail', fn ($d) => str_contains($d, 'Usuarios y roles'));
});

it('una empresa no ve ni cambia los roles base del panel', function () {
    $this->getJson('/api/v1/internal/catalogs/company-roles', authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertForbidden();
});

it('al quitar un permiso del rol base se quita de los roles personalizados que derivan de él', function () {
    $c = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $hr = collect($this->getJson('/api/v1/company/roles/manage', $c)->assertOk()->json('data.roles'))->firstWhere('code', 'hr')['permissions'];
    $this->undo[] = ['hr', $hr];
    $drop = $hr[0];
    $id = $this->postJson('/api/v1/company/roles', ['base_role_code' => 'hr', 'name' => 'RR. HH. de planta', 'permissions' => $hr], $c)->assertCreated()->json('data.id');

    app('auth')->forgetGuards();
    $this->putJson('/api/v1/internal/catalogs/company-roles/hr', ['permissions' => array_slice($hr, 1), 'reason' => 'Se retira un permiso'], $this->o)->assertOk()
        ->assertJsonPath('data.removed', 1)->assertJsonPath('data.custom_roles_trimmed', 1);
    app('auth')->forgetGuards();
    $custom = collect($this->getJson('/api/v1/company/roles/manage', $c)->json('data.custom_roles'))->firstWhere('id', $id);
    expect($custom['permissions'])->not->toContain($drop)->toHaveCount(count($hr) - 1);
});
