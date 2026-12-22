<?php

// Revisión de seguridad (análisis externo, módulos AUL, SUN y otros): pruebas de los arreglos que no dependen de
// carreras entre conexiones. Http::fake: nada sale a Moodle.

use App\Core\Auth\Permissions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AUL'", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

it('Moodle: si cambia la dirección hay que pegar el token de nuevo; el guardado no viaja a otro servidor', function () {
    $calls = [];
    Http::fake(['*' => function (Request $r) use (&$calls) {
        $calls[] = $r->url();

        return Http::response(['sitename' => 'Moodle', 'release' => '4.4', 'functions' => []], 200);
    }]);
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->putJson('/api/v1/aul/admin/moodle', ['base_url' => 'https://moodle.example.com', 'token' => 'tok-analisis-1'], $h)->assertOk();

    // Misma dirección sin token: se conserva el guardado (como antes).
    $this->putJson('/api/v1/aul/admin/moodle', ['base_url' => 'https://moodle.example.com', 'token' => ''], $h)->assertOk();
    // Otra dirección sin token: 422 y la dirección no cambia.
    $this->putJson('/api/v1/aul/admin/moodle', ['base_url' => 'https://otro-servidor.example.net', 'token' => ''], $h)
        ->assertStatus(422)->assertJsonValidationErrors('token');
    $this->getJson('/api/v1/aul/admin/moodle', $h)->assertOk()->assertJsonPath('data.connection.base_url', 'https://moodle.example.com');
    expect(array_filter($calls, fn ($u) => str_contains($u, 'otro-servidor')))->toBe([]);
});

it('SUN: armar el expediente exige sun.inspection_dossiers.generate, no basta con verlo', function () {
    $route = collect(Route::getRoutes()->getRoutes())
        ->first(fn ($r) => $r->uri() === 'api/v1/sun/dossiers/{dossier}/build' && in_array('POST', $r->methods(), true));
    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('permission:sun.inspection_dossiers.generate');
});
