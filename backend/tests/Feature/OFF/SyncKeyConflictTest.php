<?php

// App offline (M-OFF): RN-OFF-04 llave local derivada de la sesión (material por dispositivo, usuario y versión), docs/16 §6
// un conflicto sin resolver impide cerrar el registro, y M-OFF §11 reporte de conflictos por tipo y de operaciones rechazadas.

use App\Core\Auth\Permissions;
use App\Modules\OFF\Services\SyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $db = DB::connection('platform');
    $this->flags = $db->select("select id, mode, source from feature_flags where company_id = ? and module_code in ('OFF', 'ATS', 'ACT')", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('OFF', 'ATS', 'ACT')", [HUAYLAS_ID]);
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

function skAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function skBatch(array $ops, string $device): array
{
    return ['batch_uuid' => (string) Str::uuid7(), 'device_uid' => $device, 'platform' => 'web_pwa', 'operations' => $ops];
}

function skXlsxText(string $bin): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'xl');
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive;
    $zip->open($tmp);
    $text = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (str_starts_with($name, 'xl/worksheets/') || $name === 'xl/sharedStrings.xml') {
            $text .= $zip->getFromIndex($i);
        }
    }
    $zip->close();
    unlink($tmp);

    return html_entity_decode(strip_tags(str_replace('<', ' <', $text)));
}

it('RN-OFF-04: entrega a la sesión el material de la llave local del dispositivo; cambia por dispositivo y al revocarlo', function () {
    $h = $this->h;
    $uid = 'pwa-llave-'.substr(md5(uniqid()), 0, 6);
    $a = $this->postJson('/api/v1/sync/devices', ['device_uid' => $uid, 'platform' => 'web_pwa'], $h)->assertOk()->json('data');
    expect(strlen(base64_decode($a['local_key'], true)))->toBe(32)->and($a['local_key_version'])->toBe(1);
    expect($this->postJson('/api/v1/sync/devices', ['device_uid' => $uid, 'platform' => 'web_pwa'], $h)->json('data.local_key'))->toBe($a['local_key']);
    $b = $this->postJson('/api/v1/sync/devices', ['device_uid' => $uid.'-b', 'platform' => 'web_pwa'], $h)->json('data.local_key');
    expect($b)->not->toBe($a['local_key']);

    // El material no se guarda: se recalcula; al revocar sube la versión y el anterior deja de servir.
    $id = $a['device']['id'];
    $this->postJson("/api/v1/sync/devices/{$id}/revoke", ['reason' => 'Equipo extraviado'], $h)->assertOk();
    $d = skAs(fn () => DB::selectOne('select * from devices where id = ?', [$id]));
    expect($d->local_key_version)->toBe(2)->and(app(SyncService::class)->localKey($d))->not->toBe($a['local_key']);
    $this->postJson('/api/v1/sync/devices', ['device_uid' => $uid, 'platform' => 'web_pwa'], $h)->assertStatus(403)->assertJsonMissingPath('data.local_key');
});

it('docs/16 §6: un conflicto de sincronización sin resolver impide cerrar el registro; resuelto, se cierra', function () {
    $h = $this->h;
    $ats = skAs(function () {
        $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;

        return DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, status, started_at) values (?, ?, 'Izaje de vigas', ?, current_date, 'active', now() - interval '1 hour') returning id",
            [HUAYLAS_ID, 'ATS-SK-'.random_int(10000, 99999), $site])->id;
    });
    $op = ['idempotency_key' => (string) Str::uuid7(), 'op' => 'update', 'entity' => 'ats_forms', 'entity_id' => $ats, 'base_version' => 99,
        'payload' => ['closing_notes' => 'Desde el equipo'], 'created_at_device' => now()->subMinutes(5)->toIso8601String()];
    $r = $this->postJson('/api/v1/sync/batches', skBatch([$op], 'pwa-cierre-'.substr(md5(uniqid()), 0, 6)), $h)->assertOk()->json('data.results.0');
    expect($r['result'])->toBe('conflict');

    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'closed'], $h)->assertStatus(409)
        ->assertJsonPath('detail', fn ($m) => str_contains($m, 'conflicto'));
    $conflict = collect($this->getJson('/api/v1/sync/conflicts', $h)->json('data'))->firstWhere('entity_id', $ats);
    $this->postJson("/api/v1/sync/conflicts/{$conflict['id']}/resolve", ['resolution' => 'server_wins'], $h)->assertOk();
    $this->patchJson("/api/v1/records/ATS/ats_forms/{$ats}", ['status' => 'closed'], $h)->assertOk();
});

it('M-OFF §11: el reporte trae los conflictos por tipo y las operaciones rechazadas con su motivo', function () {
    $h = $this->h;
    $device = 'pwa-reporte-'.substr(md5(uniqid()), 0, 6);
    $ats = skAs(function () {
        $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;

        return DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, status) values (?, ?, 'Pintura', ?, current_date, 'draft') returning id",
            [HUAYLAS_ID, 'ATS-SK-'.random_int(10000, 99999), $site])->id;
    });
    $ops = [
        ['idempotency_key' => (string) Str::uuid7(), 'op' => 'update', 'entity' => 'ats_forms', 'entity_id' => $ats, 'base_version' => 42, 'payload' => ['task' => 'Otra']],
        ['idempotency_key' => (string) Str::uuid7(), 'op' => 'create', 'entity' => 'medical_exams', 'entity_id' => (string) Str::uuid7(), 'payload' => []],
    ];
    $res = $this->postJson('/api/v1/sync/batches', skBatch($ops, $device), $h)->assertOk()->json('data.results');
    expect(array_column($res, 'result'))->toBe(['conflict', 'rejected']);

    $text = skXlsxText($this->get('/api/v1/sync/report.xlsx', $h)->assertOk()->getContent());
    expect($text)->toContain('Conflictos por tipo')->toContain('Editado también en el servidor')
        ->toContain('Operaciones rechazadas')->toContain('Este registro no se puede capturar sin conexión.');
});
