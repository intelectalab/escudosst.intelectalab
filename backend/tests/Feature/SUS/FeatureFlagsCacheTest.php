<?php

// docs/03 §7: los módulos por plan se guardan por empresa en el caché y se borran al cambiar la suscripción.

use App\Core\Auth\FeatureFlags;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['escudo.flags.cache_seconds' => 300]);
    Cache::flush();
    // Como en una petición: los flags se leen con la empresa activa (RLS).
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
});

it('guarda el modo de los módulos por empresa y no vuelve a la base hasta que se borra', function () {
    expect(FeatureFlags::mode(ANDINAS_ID, 'TRB'))->toBe('enabled');

    DB::listen(fn ($q) => str_contains($q->sql, 'from feature_flags') ? throw new RuntimeException('consultó la base') : null);
    expect(FeatureFlags::mode(ANDINAS_ID, 'trb'))->toBe('enabled')
        ->and(FeatureFlags::mode(ANDINAS_ID, 'NOEXISTE'))->toBe('locked');
});

it('una excepción del Dueño cambia el acceso al momento, sin esperar a que venza el caché', function () {
    $GLOBALS['sus_tokens'] = [];
    $before = DB::connection('platform')->selectOne("select mode, source, reason, valid_until from feature_flags where company_id = ? and module_code = 'INS'", [ANDINAS_ID]);
    $docToken = tokenFor(PROFESIONAL_EMAIL);
    $ownerToken = tokenFor(ADMIN_EMAIL);
    $doc = fn () => authHeaders($docToken, ANDINAS_ID);
    $owner = fn () => authHeaders($ownerToken);
    $this->getJson('/api/v1/ins/dashboard', $doc())->assertOk();   // queda en caché como «enabled»

    $this->putJson('/api/v1/internal/companies/'.ANDINAS_ID.'/modules/INS/override', ['mode' => 'locked', 'reason' => 'Prueba del caché de flags'], $owner())->assertOk();
    $this->getJson('/api/v1/ins/dashboard', $doc())->assertStatus(403)->assertJsonPath('type', 'module_not_in_plan');

    $this->deleteJson('/api/v1/internal/companies/'.ANDINAS_ID.'/modules/INS/override', ['reason' => 'Fin de la prueba del caché'], $owner())->assertOk();
    $this->getJson('/api/v1/ins/dashboard', $doc())->assertOk();
    expect(DB::connection('platform')->selectOne("select mode, source from feature_flags where company_id = ? and module_code = 'INS'", [ANDINAS_ID])->mode)->toBe($before->mode);
});

it('forgetAll recalcula todas las empresas (actualización del sistema)', function () {
    FeatureFlags::mode(ANDINAS_ID, 'TRB');
    DB::connection('platform')->update("update feature_flags set mode = 'read_only' where company_id = ? and module_code = 'TRB'", [ANDINAS_ID]);
    expect(FeatureFlags::mode(ANDINAS_ID, 'TRB'))->toBe('enabled');   // sigue el caché
    FeatureFlags::forgetAll();
    expect(FeatureFlags::mode(ANDINAS_ID, 'TRB'))->toBe('read_only');
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'TRB'", [ANDINAS_ID]);
});
