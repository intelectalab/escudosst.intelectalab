<?php

// Programa de copias (docs/10 §2): en producción la API no tiene las llaves de las copias. Los botones dejan un pedido y lo atiende
// otro programa, que valida lo que recibe. Las limpiezas usan un usuario que no puede leer ni borrar tablas por su cuenta.

use App\Modules\SUS\Services\BackupAgent;
use App\Modules\SUS\Services\BackupService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Redis::del('escudo:copias:pedidos', 'escudo:copias:estado', 'escudo:copias:latido');
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    Redis::del('escudo:copias:pedidos', 'escudo:copias:estado', 'escudo:copias:latido');
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

it('en producción el botón deja el pedido y la API no hace la copia', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    app(BackupAgent::class)->publish();
    config(['escudo.program' => 'api', 'escudo.backups.key' => null, 'escudo.backups.medical_key' => null]);
    $before = DB::connection('platform')->selectOne('select count(*) as n from backup_runs')->n;

    $this->postJson('/api/v1/internal/backups', [], $h)->assertStatus(202);
    $this->postJson('/api/v1/internal/backups/restore-test', ['target' => 'medical'], $h)->assertStatus(202);

    expect(DB::connection('platform')->selectOne('select count(*) as n from backup_runs')->n)->toBe($before);
    $orders = array_map(fn ($r) => json_decode($r, true), Redis::lrange('escudo:copias:pedidos', 0, -1));
    expect(array_column($orders, 'kind'))->toBe(['backup', 'restore_test'])->and(array_column($orders, 'target'))->toBe(['all', 'medical']);
    $this->getJson('/api/v1/internal/backups', $h)->assertOk()->assertJsonPath('data.config.keys_ready', true)->assertJsonPath('data.config.service_ok', true);
});

it('si el programa de copias está detenido, el botón y el panel lo dicen', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    config(['escudo.program' => 'api']);
    $this->postJson('/api/v1/internal/backups', [], $h)->assertStatus(503);
    $this->getJson('/api/v1/internal/backups', $h)->assertOk()->assertJsonPath('data.config.service_ok', false);
    $this->artisan('escudo:copias:check')->assertExitCode(1);
    app(BackupAgent::class)->publish();
    BackupAgent::beat();
    $this->artisan('escudo:copias:check')->assertExitCode(0);
});

it('un pedido que no se entiende se descarta sin hacer nada', function () {
    $mock = Mockery::mock(BackupService::class);
    $mock->shouldNotReceive('runAll');
    $mock->shouldNotReceive('run');
    app()->instance(BackupService::class, $mock);
    foreach (['nada', '{}', '{"kind":"borrar","target":"all"}', '{"kind":"backup","target":"../x"}', '{"kind":"backup","target":"all","actor":"1; drop"}'] as $raw) {
        app(BackupAgent::class)->handle($raw);
    }
    expect(true)->toBeTrue();
});

it('el usuario de las limpiezas no lee ni borra tablas: solo llama a sus funciones, con plazo válido', function () {
    $db = DB::connection('purge');
    foreach (['select 1 from workers', 'delete from xapi_statements', 'delete from access_events', 'delete from cookie_consents', 'drop table site_events_default'] as $sql) {
        expect(fn () => $db->unprepared($sql))->toThrow(QueryException::class);
    }
    expect(fn () => $db->select('select purge_access_events(?::uuid, 0)', [HUAYLAS_ID]))->toThrow(QueryException::class)
        ->and(fn () => $db->select('select purge_cookie_consents(0)'))->toThrow(QueryException::class)
        ->and(fn () => $db->select("select purge_web_partitions('workers', 12)"))->toThrow(QueryException::class)
        ->and($db->selectOne('select purge_xapi_statements(?::uuid, ?::uuid[]) as n', [HUAYLAS_ID, '{}'])->n)->toBe(0)
        ->and($db->selectOne('select purge_access_events(?::uuid, 36500) as n', [HUAYLAS_ID])->n)->toBe(0);
    // La aplicación no puede llamarlas.
    expect(fn () => DB::transaction(fn () => DB::select('select purge_cookie_consents(1)')))->toThrow(QueryException::class);
});
