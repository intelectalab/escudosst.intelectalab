<?php

// Pendientes de código, grupo 4 · RN-SUS-02: excepción de un módulo por empresa (en un archivo aparte: refresh_feature_flags
// corre por la conexión de la plataforma y no debe esperar filas que la prueba deje bloqueadas en su propia transacción).

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('el dueño de la plataforma da y quita una excepción de módulo; sin ella vuelve a lo que da el plan', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $before = DB::connection('platform')->selectOne("select id, mode, source, reason, valid_until from feature_flags where company_id = ? and module_code = 'IAA'", [HUAYLAS_ID]);
    try {
        $this->putJson('/api/v1/internal/companies/'.HUAYLAS_ID.'/modules/IAA/override', ['mode' => 'enabled'], $h)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->putJson('/api/v1/internal/companies/'.HUAYLAS_ID.'/modules/IAA/override', ['mode' => 'enabled', 'reason' => 'Piloto de la IA por 30 días'], $h)
            ->assertOk()->assertJsonPath('data.source', 'override')->assertJsonPath('data.mode', 'enabled');
        DB::connection('platform')->select('select refresh_feature_flags(?)', [HUAYLAS_ID]);
        expect(DB::connection('platform')->selectOne('select mode from feature_flags where id = ?', [$before->id])->mode)->toBe('enabled');
        $r = $this->deleteJson('/api/v1/internal/companies/'.HUAYLAS_ID.'/modules/IAA/override', ['reason' => 'Terminó el piloto'], $h)->assertOk();
        expect($r->json('data.source'))->not->toBe('override');
        expect(DB::connection('platform')->selectOne("select count(*) as n from audit_logs where action in ('module_override_set', 'module_override_removed') and entity_id = ?", [$before->id])->n)->toBeGreaterThanOrEqual(2);
    } finally {
        DB::connection('platform')->update('update feature_flags set mode = ?, source = ?, reason = ?, valid_until = ? where id = ?', [$before->mode, $before->source, $before->reason, $before->valid_until, $before->id]);
    }
});
