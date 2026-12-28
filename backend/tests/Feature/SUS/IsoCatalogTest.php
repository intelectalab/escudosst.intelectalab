<?php

// M-ISO (platform_owner): el Dueño mantiene el catálogo de normas y cláusulas ISO; Soporte solo lo ve.
// Las escrituras van por la conexión de la plataforma: la prueba las revierte con su propia transacción.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('el Dueño edita la norma y agrega y edita cláusulas sin repetir números', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL)) + ['Accept' => 'application/json'];
    $db = DB::connection('platform');
    $db->beginTransaction();
    try {
        $std = collect($this->getJson('/api/v1/internal/catalogs/iso', $h)->assertOk()->json('data'))->firstWhere('code', 'ISO45001');
        expect($std['clauses'])->not->toBeEmpty();

        // Solo las tres normas que admite el catálogo, y sin duplicarlas.
        $this->postJson('/api/v1/internal/catalogs/iso-standards', ['code' => 'ISO27001', 'name' => 'Seguridad de la información'], $h)
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Por ahora el sistema admite solo ISO 45001, ISO 9001 e ISO 14001.');
        $this->postJson('/api/v1/internal/catalogs/iso-standards', ['code' => 'ISO45001', 'name' => 'Otra vez'], $h)
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Esa norma ya está en el catálogo: edítala.');
        $this->patchJson("/api/v1/internal/catalogs/iso-standards/{$std['id']}", ['name' => 'ISO 45001 Seguridad y salud en el trabajo', 'version_year' => 2018], $h)->assertOk();
        expect($db->selectOne('select name from iso_standards where id = ?', [$std['id']])->name)->toBe('ISO 45001 Seguridad y salud en el trabajo');

        $id = $this->postJson('/api/v1/internal/catalogs/iso-clauses', ['iso_standard_id' => $std['id'], 'clause_code' => '6.1.9', 'title' => 'Cláusula de prueba',
            'mapped_modules' => ['IPC', 'IPC', 'MRL']], $h)->assertCreated()->json('data.id');
        expect($db->selectOne('select mapped_modules from iso_clauses where id = ?', [$id])->mapped_modules)->toBe('{IPC,MRL}');

        $this->postJson('/api/v1/internal/catalogs/iso-clauses', ['iso_standard_id' => $std['id'], 'clause_code' => '6.1.9', 'title' => 'Repetida'], $h)
            ->assertStatus(422)->assertJsonPath('errors.clause_code.0', 'Esa norma ya tiene una cláusula con ese número.');
        $this->patchJson("/api/v1/internal/catalogs/iso-clauses/{$id}", ['clause_code' => '6.1.9', 'title' => 'Cláusula de prueba editada'], $h)->assertOk();
        $this->patchJson("/api/v1/internal/catalogs/iso-clauses/{$id}", ['mapped_modules' => ['ipc']], $h)
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains(json_encode($e, JSON_UNESCAPED_UNICODE), 'código de tres letras'));
        // La descripción se escribe con la barra de formato: se guarda el HTML limpio (sin scripts) y una vacía queda en blanco.
        $this->patchJson("/api/v1/internal/catalogs/iso-clauses/{$id}", ['description' => '<p><strong><u>Explicación propia</u></strong><script>alert(1)</script></p>'], $h)->assertOk();
        $desc = $db->selectOne('select description from iso_clauses where id = ?', [$id])->description;
        expect($desc)->toContain('<strong><u>Explicación propia</u></strong>')->not->toContain('script');
        $this->patchJson("/api/v1/internal/catalogs/iso-standards/{$std['id']}", ['description' => '<p><br></p>'], $h)->assertOk();
        expect($db->selectOne('select description from iso_standards where id = ?', [$std['id']])->description)->toBeNull();
        expect($db->selectOne("select count(*) n from audit_logs where action = 'iso_clause_saved' and entity_id = ?", [$id])->n)->toBe(3);
    } finally {
        $db->rollBack();
    }
});

it('Soporte no entra al catálogo ISO: es solo del Dueño', function () {
    $std = collect($this->getJson('/api/v1/internal/catalogs/iso', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk()->json('data'))->firstWhere('code', 'ISO9001');
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$admin]);
    app('auth')->forgetGuards();
    $h = authHeaders(tokenFor(ADMIN_EMAIL)) + ['Accept' => 'application/json'];

    $this->getJson('/api/v1/internal/catalogs/iso', $h)->assertForbidden();
    $this->patchJson("/api/v1/internal/catalogs/iso-standards/{$std['id']}", ['name' => 'Cambio de Soporte'], $h)->assertForbidden();
    $this->postJson('/api/v1/internal/catalogs/iso-clauses', ['iso_standard_id' => $std['id'], 'clause_code' => '99', 'title' => 'De soporte'], $h)->assertForbidden();
});
