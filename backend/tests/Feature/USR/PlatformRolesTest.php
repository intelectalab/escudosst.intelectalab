<?php

// Panel › Equipo de la plataforma › Roles: el Dueño crea roles propios con permisos por sección («ver» o «ver y
// cambiar») y el servidor los respeta en cada sección del panel. Dueño y Soporte son los roles base y no se tocan.
// Los roles se guardan por la conexión 'platform' (fuera de la transacción de la prueba): se borran al final.

use App\Core\Auth\PlatformAccess;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    PlatformAccess::flush();
});

afterEach(function () {
    DB::connection('platform')->delete("delete from platform_roles where name like 'Prueba %'");
    PlatformAccess::flush();
});

function rolesAs(string $role): void
{
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update('update users set platform_role = ? where id = ?', [$role, $admin]);
    app('auth')->forgetGuards();
    $GLOBALS['sus_tokens'] = [];
    PlatformAccess::flush();
}

it('el Dueño crea, cambia y borra roles propios; los base no se tocan', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $list = $this->getJson('/api/v1/internal/platform-roles', $h)->assertOk();
    expect(collect($list->json('data'))->pluck('code'))->toContain('owner', 'support', 'billing', 'web_content', 'sales')
        ->and(collect($list->json('sections'))->pluck('code'))->toContain('accounts', 'site', 'health');

    $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Vacío', 'permissions' => ['accounts' => 'none']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
    $code = $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Cobros', 'permissions' => ['accounts' => 'view', 'billing' => 'edit']], $h)
        ->assertCreated()->json('data.code');
    expect($code)->toBe('prueba_cobros');
    $this->postJson('/api/v1/internal/platform-roles', ['name' => 'prueba cobros', 'permissions' => ['metrics' => 'view']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('name');
    $this->patchJson("/api/v1/internal/platform-roles/{$code}", ['name' => 'Prueba Cobros', 'permissions' => ['accounts' => 'view', 'billing' => 'edit', 'metrics' => 'view']], $h)->assertOk();
    $this->patchJson('/api/v1/internal/platform-roles/owner', ['name' => 'Otro', 'permissions' => ['accounts' => 'view']], $h)->assertStatus(422);
    $this->deleteJson('/api/v1/internal/platform-roles/support', [], $h)->assertStatus(422);

    // Se puede asignar al invitar; un rol que no existe, no.
    $this->postJson('/api/v1/internal/team', ['full_name' => 'Ana Prueba Rol', 'email' => 'ana.rol@escudo.test', 'platform_role' => 'no_existe'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('platform_role');
    $this->deleteJson("/api/v1/internal/platform-roles/{$code}", [], $h)->assertNoContent();
});

it('una persona con rol propio solo entra a sus secciones y solo cambia donde tiene «ver y cambiar»', function () {
    $owner = authHeaders(tokenFor(ADMIN_EMAIL));
    $code = $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Cobranzas', 'permissions' => ['accounts' => 'view', 'billing' => 'edit']], $owner)
        ->assertCreated()->json('data.code');
    rolesAs($code);
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $any = '00000000-0000-0000-0000-000000000001';

    $me = $this->getJson('/api/v1/me', $h)->assertOk();
    expect($me->json('platform_role'))->toBe($code)->and($me->json('platform_permissions'))->toEqual(['accounts' => 'view', 'billing' => 'edit']);

    $this->getJson('/api/v1/internal/accounts', $h)->assertOk();
    $this->getJson('/api/v1/internal/billing', $h)->assertOk();
    $this->getJson('/api/v1/internal/notifications', $h)->assertOk();
    // «Ver» en cuentas: no registra pagos ni crea cuentas.
    $this->postJson("/api/v1/internal/subscriptions/{$any}/payments", [], $h)->assertForbidden()
        ->assertJsonPath('detail', 'Tu rol solo puede ver esta sección: no puede hacer cambios. Pídeselo a un Dueño.');
    $this->postJson('/api/v1/internal/accounts', [], $h)->assertForbidden();
    // «Ver y cambiar» en facturación: también exporta (lo que antes era solo del Dueño).
    $this->get('/api/v1/internal/reports/invoices.xlsx', $h)->assertOk();
    // Secciones sin acceso, el equipo y los roles.
    $this->getJson('/api/v1/internal/plans', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/site/settings', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/team', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/platform-roles', $h)->assertForbidden();
    $this->get('/api/v1/internal/reports/accounts.xlsx', $h)->assertForbidden();
});

it('el Dueño ve todo y Soporte sigue como antes', function () {
    $me = $this->getJson('/api/v1/me', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk();
    expect($me->json('platform_permissions.team'))->toBe('edit')->and($me->json('platform_permissions.providers'))->toBe('edit');

    rolesAs('support');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    expect($this->getJson('/api/v1/me', $h)->json('platform_permissions.accounts'))->toBe('view');
    $this->getJson('/api/v1/internal/plans', $h)->assertOk();
    $this->getJson('/api/v1/internal/platform-roles', $h)->assertForbidden();
});
