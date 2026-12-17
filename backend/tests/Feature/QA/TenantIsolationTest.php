<?php

// docs/12 §2: aislamiento multiempresa en todos los registros de los módulos, con Tests\Support\TenantIsolation.
// Empresa A = Corporativo (con todos los módulos activos durante la prueba); empresa B = Profesional, con sus datos de prueba.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantIsolation;

function isoTables(): array
{
    $reg = json_decode((string) file_get_contents(__DIR__.'/../../../resources/registry/registry.json'), true);
    $out = [];
    foreach ($reg['modules'] as $module => $tables) {
        foreach ($tables as $table) {
            $out["{$module} · {$table}"] = [$module, $table];
        }
    }

    return $out;
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->isoFlags = $db->select("select id, mode, source from feature_flags where company_id = ? and mode <> 'enabled' and deleted_at is null", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and mode <> 'enabled' and deleted_at is null", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    $db = DB::connection('platform');
    foreach ($this->isoFlags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

it('un registro de otra empresa no se ve, no se toca y no se puede referenciar', function (string $module, string $table) {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    if (! in_array(strtolower($module).".{$table}.read", test()->getJson('/api/v1/me/permissions', $h)->assertOk()->json('data'), true)) {
        $this->markTestSkipped('Ningún rol de A lee esta tabla.');
    }
    $done = TenantIsolation::assertIsolated($this, $module, $table, $h, HUAYLAS_ID, ANDINAS_ID);
    if ($done === null) {
        $this->markTestSkipped('La empresa B no tiene registros de esta tabla en los datos de prueba.');
    }
    expect($done)->toContain('detalle');
})->with(isoTables());
