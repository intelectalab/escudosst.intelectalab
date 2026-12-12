<?php

// OBS-03: observación de conducta sin señal. La captura rápida (observación + comportamientos) viaja en una sola operación,
// se aplica con las mismas reglas que en línea y el paquete del equipo trae la lista vigente y las áreas. OFF se vende (docs/03 §6).

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code in ('OFF', 'OBS')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('OFF', 'OBS')", [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    foreach ($this->flags as $f) {
        $db->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function soOp(array $payload): array
{
    return ['idempotency_key' => (string) Str::uuid7(), 'op' => 'create', 'entity' => 'behavior_observations', 'entity_id' => (string) Str::uuid7(),
        'payload' => $payload, 'created_at_device' => now()->subMinutes(30)->toIso8601String()];
}

function soBatch(array $ops): array
{
    return ['batch_uuid' => (string) Str::uuid7(), 'device_uid' => 'pwa-obs-1', 'platform' => 'web_pwa', 'operations' => $ops];
}

function soSetup($test): array
{
    $site = $test->postJson('/api/v1/records/TEN/sites', ['code' => 'SO-'.substr(uniqid(), -5), 'name' => 'Sede de observación offline'], $test->h)->assertCreated()->json('data.id');
    $test->postJson('/api/v1/obs/lists', ['items' => [['category' => 'ppe', 'behavior' => 'Usa casco'], ['category' => 'tools', 'behavior' => 'Herramienta en buen estado']]], $test->h)->assertOk();
    $test->postJson('/api/v1/obs/lists/publish', [], $test->h)->assertOk();

    return ['site' => $site, 'items' => [
        ['category' => 'ppe', 'behavior' => 'Usa casco', 'result' => 'safe'],
        ['category' => 'tools', 'behavior' => 'Herramienta en buen estado', 'result' => 'at_risk'],
    ]];
}

it('aplica la observación capturada sin señal con sus comportamientos y no la duplica al reenviarla', function () {
    $s = soSetup($this);
    $day = now('America/Lima')->subDay()->format('Y-m-d');
    $op = soOp(['site_id' => $s['site'], 'feedback_given' => true, 'task_observed' => 'Armado de andamio', 'observed_on' => $day, 'items' => $s['items']]);
    $res = $this->postJson('/api/v1/sync/batches', soBatch([$op]), $this->h)->assertOk();
    expect($res->json('data.results.0.result'))->toBe('applied', (string) json_encode($res->json()));
    $id = $res->json('data.results.0.entity_id');
    $o = DB::selectOne('select status, observed_on::text as d, safe_count, at_risk_count, idempotency_key, client_created_at, behavior_list_id from behavior_observations where id = ?', [$id]);
    expect($o->status)->toBe('submitted')->and($o->d)->toBe($day)->and((int) $o->safe_count)->toBe(1)->and((int) $o->at_risk_count)->toBe(1)
        ->and($o->idempotency_key)->toBe($op['idempotency_key'])->and($o->client_created_at)->not->toBeNull()->and($o->behavior_list_id)->not->toBeNull();

    $again = $this->postJson('/api/v1/sync/batches', soBatch([$op]), $this->h)->assertOk();
    expect($again->json('data.results.0.entity_id'))->toBe($id);
    expect((int) DB::selectOne('select count(*) as n from behavior_observation_items where observation_id = ? and deleted_at is null', [$id])->n)->toBe(2);
});

it('rechaza con su motivo la observación sin ningún comportamiento marcado', function () {
    $s = soSetup($this);
    $items = array_map(fn ($i) => ['result' => 'not_observed'] + $i, $s['items']);
    $res = $this->postJson('/api/v1/sync/batches', soBatch([soOp(['site_id' => $s['site'], 'feedback_given' => false, 'items' => $items])]), $this->h)->assertOk();
    expect($res->json('data.results.0.result'))->toBe('rejected')
        ->and($res->json('data.results.0.reason'))->toContain('al menos un comportamiento');
});

it('rechaza una fecha de observación futura', function () {
    $s = soSetup($this);
    $op = soOp(['site_id' => $s['site'], 'feedback_given' => true, 'observed_on' => now('America/Lima')->addDays(2)->format('Y-m-d'), 'items' => $s['items']]);
    $res = $this->postJson('/api/v1/sync/batches', soBatch([$op]), $this->h)->assertOk();
    expect($res->json('data.results.0.result'))->toBe('rejected')->and($res->json('data.results.0.reason'))->toContain('futura');
});

it('el paquete del equipo trae la lista vigente de comportamientos y las áreas', function () {
    soSetup($this);
    $pkg = $this->getJson('/api/v1/sync/package', $this->h)->assertOk()->json('data');
    expect($pkg['behavior_list']['items'])->toHaveCount(2)->and($pkg)->toHaveKey('areas');
});

it('la app móvil offline ya se puede vender (docs/03 §6)', function () {
    expect((bool) DB::connection('platform')->selectOne("select available_in_v1 from addons where code = 'OFF'")->available_in_v1)->toBeTrue();
});
