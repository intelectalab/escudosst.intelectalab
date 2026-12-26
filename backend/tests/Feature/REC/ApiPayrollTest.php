<?php

// ESC-API-05: el sistema de planilla envía áreas, puestos y lotes de trabajadores (altas, cambios de puesto y ceses) con
// resultado por fila; lo repetido no se duplica y el cambio de puesto avisa lo que falta para el puesto nuevo.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->flag = DB::connection('platform')->selectOne("select id, mode from feature_flags where company_id = ? and module_code = 'API' and deleted_at is null", [HUAYLAS_ID]);
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'API'", [HUAYLAS_ID]);
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update memberships set role_id = (select id from roles where code = 'account_admin' and account_id is null limit 1)
                 where company_id = ? and user_id = (select id from app_auth_lookup_user(?))", [HUAYLAS_ID, CORPORATIVO_EMAIL]);
    Permissions::flush();
});

afterEach(function () {
    if ($this->flag) {
        DB::connection('platform')->update('update feature_flags set mode = ? where id = ?', [$this->flag->mode, $this->flag->id]);
    }
    Permissions::flush();
});

function appClient($t, array $scopes): array
{
    $c = $t->postJson('/api/v1/records/API/api_clients', ['name' => 'Planilla '.uniqid(), 'scopes' => $scopes], $t->h)->assertCreated()->json('data');

    return ['X-Company-Id' => HUAYLAS_ID, 'X-Api-Key' => $c['client_key'], 'X-Api-Secret' => $c['secret']];
}

it('lee y escribe áreas y puestos con su propio alcance', function () {
    $x = appClient($this, ['areas.read', 'areas.write', 'positions.write']);
    $site = $this->getJson('/api/public/v1/sites', $x)->assertOk()->json('data.0.id');
    $area = $this->postJson('/api/public/v1/areas', ['site_id' => $site, 'name' => 'Área planilla '.uniqid()], $x)->assertCreated()->json('data.id');
    $r = $this->postJson('/api/public/v1/positions', ['area_id' => $area, 'name' => 'Operario planilla '.uniqid(), 'emo_protocol_code' => 'X'], $x)->assertCreated()->json('data');
    expect($r['area_id'])->toBe($area)->and($r)->not->toHaveKey('emo_protocol_code')->and($r['code'])->not->toBeEmpty();
    $this->patchJson("/api/public/v1/positions/{$r['id']}", ['is_critical' => true], $x + ['If-Match' => $r['row_version']])->assertOk()->assertJsonPath('data.is_critical', true);
    $this->patchJson("/api/public/v1/positions/{$r['id']}", ['is_critical' => false], $x + ['If-Match' => $r['row_version']])->assertStatus(409);
    // Cada alcance abre solo lo suyo.
    $this->getJson('/api/public/v1/positions', $x)->assertForbidden();
    $this->postJson('/api/public/v1/workers/batch', ['rows' => [['document_number' => '1']]], $x)->assertForbidden();
});

it('procesa un lote por filas, no duplica al repetir y permite reenviar solo las fallidas', function () {
    $x = appClient($this, ['workers.write', 'areas.read', 'positions.read', 'positions.write']);
    $site = $this->getJson('/api/public/v1/sites', $x)->assertOk()->json('data.0.id');
    $p1 = $this->postJson('/api/public/v1/positions', ['name' => 'Puesto A '.uniqid()], $x)->assertCreated()->json('data.id');
    $p2 = $this->postJson('/api/public/v1/positions', ['name' => 'Puesto B '.uniqid()], $x)->assertCreated()->json('data.id');
    $doc = (string) random_int(40000000, 49999999);
    $bad = (string) random_int(50000000, 59999999);
    $rows = [
        ['reference' => 'E-1', 'document_number' => $doc, 'first_name' => 'Lote', 'paternal_last_name' => 'Uno', 'hire_on' => '2026-01-05', 'current_site_id' => $site, 'current_position_id' => $p1],
        ['reference' => 'E-2', 'document_number' => $bad, 'first_name' => 'Sin apellido'],
        ['reference' => 'E-3', 'first_name' => 'Sin documento'],
    ];
    $b = $this->postJson('/api/public/v1/workers/batch', ['rows' => $rows], $x + ['Idempotency-Key' => 'lote-1'])->assertOk()->json('data');
    expect($b['status'])->toBe('completed_with_errors')->and($b['ok_rows'])->toBe(1)->and($b['error_rows'])->toBe(2)
        ->and(array_column($b['rows'], 'result'))->toBe(['created', 'error', 'error'])->and($b['rows'][1]['errors'])->toHaveKey('paternal_last_name')
        ->and($b['rows'][2]['errors'])->toHaveKey('document_number');
    $w = $b['rows'][0]['worker_id'];
    // La repetición devuelve lo mismo y no crea otro lote.
    $this->postJson('/api/public/v1/workers/batch', ['rows' => $rows], $x + ['Idempotency-Key' => 'lote-1'])->assertOk()->assertHeader('Idempotent-Replay', 'true')->assertJsonPath('data.id', $b['id']);
    $this->getJson("/api/public/v1/workers/batch/{$b['id']}", $x)->assertOk()->assertJsonPath('data.rows.1.reference', 'E-2');
    // Otro cliente no lo ve.
    $this->getJson("/api/public/v1/workers/batch/{$b['id']}", appClient($this, ['workers.write']))->assertNotFound();

    // Solo la fallida, corregida; y un cambio de puesto.
    $r = $this->postJson('/api/public/v1/workers/batch', ['rows' => [['paternal_last_name' => 'Dos'] + $rows[1], ['document_number' => $doc, 'current_position_id' => $p2]]], $x)->assertOk()->json('data');
    expect(array_column($r['rows'], 'result'))->toBe(['created', 'updated']);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $n = DB::select("select body from notifications where event_code = 'trb.position_change_pending' and subject_id = ?", [$w]);
    expect($n)->not->toBeEmpty()->and($n[0]->body)->toContain('le falta para su nuevo puesto')->toContain('Puesto B');

    // Cese: queda cesado con su historial, sin contar entre los pendientes.
    $t = $this->postJson('/api/public/v1/workers/batch', ['rows' => [['document_number' => $doc, 'termination_on' => '2026-12-01', 'termination_reason' => 'Renuncia']]], $x)->assertOk()->json('data');
    expect($t['rows'][0]['result'])->toBe('terminated')->and($t['rows'][0]['worker_id'])->toBe($w);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $row = DB::selectOne('select status, deleted_at from workers where id = ?', [$w]);
    expect($row->status)->toBe('terminated')->and($row->deleted_at)->toBeNull()
        ->and((int) DB::selectOne('select count(*) as n from worker_assignments where worker_id = ? and ends_on is null and deleted_at is null', [$w])->n)->toBe(0)
        ->and((int) DB::selectOne('select count(*) as n from worker_assignments where worker_id = ? and deleted_at is null', [$w])->n)->toBeGreaterThan(0);

    // El documento completo no queda en el detalle del lote y la carga se ve en Trabajadores.
    expect(DB::selectOne('select string_agg(payload::text, chr(10)) as p from bulk_import_rows where bulk_import_id = ?', [$b['id']])->p)->not->toContain($doc);
    expect(collect($this->getJson('/api/v1/trb/imports', $this->h)->assertOk()->json('data'))->firstWhere('id', $b['id'])['template_version'])->toBe('API');
    $this->postJson('/api/public/v1/workers/batch', ['rows' => []], $x)->assertStatus(422);
    $this->postJson('/api/public/v1/workers/batch', ['rows' => array_fill(0, 101, ['document_number' => '1'])], $x)->assertStatus(422);
});
