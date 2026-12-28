<?php

// docs/05 §1 y M-SUS: Soporte de la plataforma consulta cuentas y suscripciones, pero solo el Dueño los cambia,
// registra cobros, cambia catálogos globales o exporta reportes.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('Soporte ve cuentas, pero no las cambia, no exporta ni entra a los planes', function () {
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$admin]);
    app('auth')->forgetGuards();
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $any = '00000000-0000-0000-0000-000000000001';

    $this->getJson('/api/v1/internal/plans', $h)->assertForbidden();   // los planes no son parte de su trabajo
    $this->getJson('/api/v1/internal/accounts', $h)->assertOk();

    $this->patchJson('/api/v1/internal/plans/E', ['name' => 'Cambio de soporte'], $h)->assertForbidden();
    $this->putJson('/api/v1/internal/plans/E/modules/MAG', ['included' => true], $h)->assertForbidden();
    $this->patchJson('/api/v1/internal/addons/AUL', ['name' => 'Cambio de soporte'], $h)->assertForbidden();
    $this->postJson('/api/v1/internal/accounts', [], $h)->assertForbidden();
    $this->postJson("/api/v1/internal/accounts/{$any}/companies/{$any}/admins/{$any}/resend", [], $h)->assertForbidden();
    foreach (['change-plan', 'suspend', 'reactivate', 'addons', 'payments'] as $action) {
        $this->postJson("/api/v1/internal/subscriptions/{$any}/{$action}", [], $h)->assertForbidden();
    }
    $this->deleteJson("/api/v1/internal/subscriptions/{$any}/addons/AUL", [], $h)->assertForbidden();
    $this->postJson('/api/v1/internal/catalogs/holidays', ['date' => '2030-01-02', 'name' => 'Feriado de soporte'], $h)->assertForbidden();
    $this->postJson('/api/v1/internal/catalogs/hazards', ['name' => 'Peligro de soporte'], $h)->assertForbidden();
    $this->get('/api/v1/internal/reports/accounts.xlsx', $h)->assertForbidden();
    $this->get('/api/v1/internal/reports/invoices.xlsx', $h)->assertForbidden();
});
