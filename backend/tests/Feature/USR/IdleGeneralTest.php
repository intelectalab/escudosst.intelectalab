<?php

// Cierre por inactividad: valor general del Dueño (Panel › Catálogos globales › Parámetros legales), ajuste de cada empresa
// por encima, y qué cuenta como uso (lo que la página pide sola no cuenta).

use App\Core\Auth\IdlePolicy;
use App\Core\Http\ApiProblem;
use App\Modules\SUS\Services\CatalogsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->started = $db->selectOne("select now() - interval '1 second' as t")->t;
    $this->params = $db->select("select id, valid_to from legal_parameters where company_id is null and key in ('idle_minutes', 'idle_minutes_medical')");
});

afterEach(function () {
    // La conexión «platform» no entra en la transacción de la prueba: se deja como estaba.
    $db = DB::connection('platform');
    $db->delete("delete from legal_parameters where company_id is null and key in ('idle_minutes', 'idle_minutes_medical') and created_at >= ?", [$this->started]);
    foreach ($this->params as $p) {
        $db->update('update legal_parameters set valid_to = ? where id = ?', [$p->valid_to, $p->id]);
    }
    Cache::flush();
    DB::connection('pgsql')->rollBack(0);
});

function idleParam(string $key): array
{
    return collect(test()->getJson('/api/v1/internal/catalogs/legal-parameters', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk()->json('data'))
        ->where('key', $key)->firstWhere('is_current', true);
}

function setIdleParam(string $key, string $value)
{
    return test()->postJson('/api/v1/internal/catalogs/legal-parameters/'.idleParam($key)['id'].'/versions',
        ['value' => $value, 'valid_from' => date('Y-m-d'), 'reason' => 'Prueba del cierre por inactividad'], authHeaders(tokenFor(ADMIN_EMAIL)));
}

function idleMinutesOf(string $email): int
{
    $uid = DB::connection('platform')->selectOne('select id from users where email = ?', [$email])->id;
    Cache::forget("idle-policy:{$uid}");

    return IdlePolicy::minutesFor($uid);
}

/** Deja la sesión como si se hubiera usado por última vez hace N segundos. */
function ageToken(string $token, int $seconds): string
{
    $id = explode('|', $token)[0];
    DB::update('update personal_access_tokens set last_used_at = now() - make_interval(secs => ?) where id = ?', [$seconds, $id]);
    app('auth')->forgetGuards();
    session()->flush();

    return $id;
}

function lastUseAge(string $id): int
{
    return (int) DB::selectOne('select extract(epoch from now() - last_used_at)::int as s from personal_access_tokens where id = ?', [$id])->s;
}

it('sin valor general rigen los del servidor y el panel los muestra', function () {
    expect(idleParam('idle_minutes'))->toMatchArray(['value' => 'por_definir', 'server_value' => 30, 'kind' => 'internal', 'area' => 'platform', 'platform_only' => false])
        ->and(idleParam('idle_minutes_medical'))->toMatchArray(['value' => 'por_definir', 'server_value' => 15, 'kind' => 'internal'])
        ->and(idleMinutesOf(ESENCIAL_EMAIL))->toBe(30)
        ->and(idleMinutesOf(ADMIN_EMAIL))->toBe(30);
});

it('el Dueño cambia el general entre 5 y 120 y rige en las empresas y en el panel', function () {
    foreach (['4', '121', 'veinte'] as $bad) {
        setIdleParam('idle_minutes', $bad)->assertStatus(422);
    }
    setIdleParam('idle_minutes', '45')->assertCreated();
    expect(idleMinutesOf(ESENCIAL_EMAIL))->toBe(45)->and(idleMinutesOf(ADMIN_EMAIL))->toBe(45);
    // Se puede corregir el mismo día y volver al del servidor; queda una sola fila vigente.
    setIdleParam('idle_minutes', '50')->assertCreated();
    expect(idleMinutesOf(ESENCIAL_EMAIL))->toBe(50)->and(idleParam('idle_minutes'))->toMatchArray(['value' => '50', 'min' => 5, 'max' => 120]);
    setIdleParam('idle_minutes', 'por_definir')->assertCreated();
    expect(idleMinutesOf(ESENCIAL_EMAIL))->toBe(30);
    setIdleParam('idle_minutes', '45')->assertCreated();
    setIdleParam('idle_minutes_medical', '8')->assertCreated();
    expect(idleMinutesOf(ESENCIAL_EMAIL))->toBe(45);   // no tiene rol médico
});

it('un usuario de empresa no puede cambiar el valor general', function () {
    $id = idleParam('idle_minutes')['id'];
    $this->postJson("/api/v1/internal/catalogs/legal-parameters/{$id}/versions", ['value' => '60', 'valid_from' => date('Y-m-d'), 'reason' => 'No debería poder'],
        authHeaders(tokenFor(ESENCIAL_EMAIL)))->assertStatus(403);
});

it('la empresa conserva su propio ajuste sobre el general; al quitarlo vuelve al general', function () {
    setIdleParam('idle_minutes', '45')->assertCreated();
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $row = fn () => collect($this->getJson('/api/v1/company-settings/USR', $h)->assertOk()->json('data'))->firstWhere('key', 'idle_minutes');
    expect($row())->toMatchArray(['value' => null, 'general' => 45]);
    $this->putJson('/api/v1/company-settings/idle_minutes', ['value' => 10], $h)->assertOk();
    expect(idleMinutesOf(CORPORATIVO_EMAIL))->toBe(10)->and(idleMinutesOf(ADMIN_EMAIL))->toBe(45)->and($row())->toMatchArray(['value' => 10, 'general' => 45]);
    $this->putJson('/api/v1/company-settings/idle_minutes', ['value' => null], $h)->assertOk();
    expect(idleMinutesOf(CORPORATIVO_EMAIL))->toBe(45);
});

it('se puede volver al valor del servidor', function () {
    $p = (object) ['key' => 'idle_minutes', 'value_type' => 'integer', 'company_id' => null];
    $catalogs = app(CatalogsService::class);
    expect($catalogs->assertParameterValue($p, 'por_definir'))->toBe('por_definir');
    // El valor propio de una empresa sí tiene que ser un número.
    $p->company_id = '00000000-0000-7000-8000-000000000001';
    expect(fn () => $catalogs->assertParameterValue($p, 'por_definir'))->toThrow(ApiProblem::class);
});

it('las consultas automáticas no cuentan como uso y no salvan una sesión vencida', function () {
    $token = tokenFor(ESENCIAL_EMAIL);
    $id = ageToken($token, 600);
    $this->getJson('/api/v1/me', authHeaders($token) + ['X-Background' => '1'])->assertOk();
    expect(lastUseAge($id))->toBeGreaterThanOrEqual(600);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/me', authHeaders($token))->assertOk();
    expect(lastUseAge($id))->toBeLessThan(10);

    ageToken($token, 31 * 60);
    $this->getJson('/api/v1/me', authHeaders($token) + ['X-Background' => '1'])->assertUnauthorized();
    expect(DB::table('personal_access_tokens')->where('id', $id)->exists())->toBeFalse();
});

it('«sigo aquí» renueva la sesión al momento; preguntar cuánto falta no la renueva', function () {
    $token = tokenFor(ESENCIAL_EMAIL);
    $id = ageToken($token, 1200);
    $r = $this->postJson('/api/v1/auth/activity', ['active' => false], authHeaders($token) + ['X-Background' => '1'])->assertOk()->json('data');
    expect($r['idle_minutes'])->toBe(30)->and($r['remaining_seconds'])->toBeGreaterThan(590)->toBeLessThanOrEqual(601);
    expect(lastUseAge($id))->toBeGreaterThanOrEqual(1200);

    ageToken($token, 40);   // menos de un minuto: el resto de peticiones no lo anotaría
    $r = $this->postJson('/api/v1/auth/activity', ['active' => true], authHeaders($token) + ['X-Background' => '0'])->assertOk()->json('data');
    expect($r['remaining_seconds'])->toBeGreaterThan(1795)->and(lastUseAge($id))->toBeLessThan(5);
});

it('sin sesión o sin el dato, responde con error y no renueva nada', function () {
    $this->postJson('/api/v1/auth/activity', ['active' => true])->assertUnauthorized();
    $this->postJson('/api/v1/auth/activity', [], authHeaders(tokenFor(ESENCIAL_EMAIL)))->assertStatus(422);
});
