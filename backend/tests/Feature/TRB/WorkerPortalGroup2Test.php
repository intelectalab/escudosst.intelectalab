<?php

// Historias pendientes de Proyectos, grupo 2 (portal del trabajador): TRB-04 (documentos del legajo), SEC-03 (consentimiento y ARCO
// desde la app), PTR-04 (PETAR vigentes donde está autorizado) y ACC-04 (reportar un incidente). Solo ve lo suyo.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function g2As(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

/** Da de alta un trabajador, activa su app y devuelve [worker_id, cabeceras del trabajador]. */
function g2Worker($test, string $dni): array
{
    $site = g2As(fn () => DB::selectOne("select id from sites where deleted_at is null and status = 'active' order by created_at limit 1")->id);
    $w = $test->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => 'Tomás', 'paternal_last_name' => 'Portal', 'current_site_id' => $site], $test->h)
        ->assertCreated()->json('data.id');
    $code = $test->postJson("/api/v1/trb/workers/{$w}/app-access", [], $test->h)->assertCreated()->json('data.code');
    app('auth')->forgetGuards();
    $s = $test->postJson('/api/v1/auth/worker/activate', ['dni' => $dni, 'code' => $code, 'pin' => '736251', 'pin_confirmation' => '736251', 'device_uid' => 'wdev-'.uniqid()])
        ->assertCreated()->json();

    return [$w, authHeaders($s['token'], HUAYLAS_ID), $site];
}

it('el trabajador ve los documentos de su legajo y no los de otro (TRB-04)', function () {
    [$w, $wh] = g2Worker($this, '71230001');
    $other = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '71230002', 'first_name' => 'Otra', 'paternal_last_name' => 'Persona'], $this->h)->json('data.id');
    [$mine, $theirs] = g2As(fn () => [
        DB::selectOne("insert into worker_documents (company_id, worker_id, document_kind, title, expires_on, status) values (?, ?, 'contract', 'Contrato 2026', current_date + 10, 'expiring') returning id", [HUAYLAS_ID, $w])->id,
        DB::selectOne("insert into worker_documents (company_id, worker_id, document_kind, title, status) values (?, ?, 'contract', 'Contrato ajeno', 'valid') returning id", [HUAYLAS_ID, $other])->id,
    ]);
    app('auth')->forgetGuards();
    $docs = $this->getJson('/api/v1/me/worker/documents', $wh)->assertOk()->json('data');
    expect(array_column($docs, 'id'))->toBe([$mine])->and($docs[0]['validity'])->toBe('expiring');
    $this->getJson("/api/v1/me/worker/documents/{$theirs}/file", $wh)->assertNotFound();
});

it('el trabajador da y retira su consentimiento, y pide ARCO con plazo (SEC-03)', function () {
    [$w, $wh] = g2Worker($this, '71230003');
    $p = $this->postJson('/api/v1/me/worker/consents', ['consent_type' => 'image_use', 'granted' => true], $wh)->assertOk()->json('data');
    $c = collect($p['consents'])->firstWhere('consent_type', 'image_use');
    expect($c['granted'])->toBeTrue()->and($c['revoked_at'])->toBeNull();
    $p = $this->postJson('/api/v1/me/worker/consents', ['consent_type' => 'image_use', 'granted' => false], $wh)->assertOk()->json('data');
    expect(collect($p['consents'])->firstWhere('consent_type', 'image_use')['revoked_at'])->not->toBeNull();
    // La constancia no se borra: el registro queda con su fecha de retiro y el método de la app.
    $row = g2As(fn () => DB::selectOne("select method, revoked_at from worker_consents where worker_id = ? and consent_type = 'image_use'", [$w]));
    expect($row->method)->toBe('app_signature')->and($row->revoked_at)->not->toBeNull();
    $this->postJson('/api/v1/me/worker/consents', ['consent_type' => 'other', 'granted' => true], $wh)->assertStatus(422);

    $p = $this->postJson('/api/v1/me/worker/arco', ['request_type' => 'access', 'description' => 'Quiero saber qué datos míos guardan'], $wh)->assertOk()->json('data');
    expect($p['arco'][0]['status'])->toBe('received')->and($p['arco'][0]['due_on'])->not->toBeNull();
    $a = g2As(fn () => DB::selectOne('select worker_id, channel from arco_requests where id = ?', [$p['arco'][0]['id']]));
    expect($a->worker_id)->toBe($w)->and($a->channel)->toBe('app');
});

it('el trabajador ve solo los PETAR vigentes en los que está autorizado (PTR-04)', function () {
    [$w, $wh, $site] = g2Worker($this, '71230004');
    $ids = g2As(function () use ($w, $site) {
        $type = DB::selectOne("insert into permit_types (company_id, code, name, category, validity_hours, requires_ats, requires_gas_test, checklist, approval_chain)
                               values (?, ?, 'Altura G2', 'work_at_height', 8, false, false, '[]'::jsonb, '[]'::jsonb) returning id", [HUAYLAS_ID, 'G2-'.substr(uniqid(), -6)])->id;
        $mk = fn (string $status, string $crew) => DB::selectOne("insert into work_permits (company_id, code, permit_type_id, site_id, work_description, valid_from, valid_until, status, crew, activated_at)
                    values (?, ?, ?, ?, 'Trabajo en techo', now() - interval '1 hour', now() + interval '6 hours', ?, ?::jsonb, case when ? = 'active' then now() end) returning id",
            [HUAYLAS_ID, 'PTR-G2-'.substr(uniqid(), -6), $type, $site, $status, $crew, $status])->id;

        return [
            'mine' => $mk('active', json_encode([['worker_id' => $w, 'name' => 'Tomás Portal', 'role' => 'ejecutor']])),
            'draft' => $mk('draft', json_encode([['worker_id' => $w, 'name' => 'Tomás Portal', 'role' => 'ejecutor']])),
            'other' => $mk('active', '[]'),
        ];
    });
    app('auth')->forgetGuards();
    $rows = $this->getJson('/api/v1/me/worker/permits', $wh)->assertOk()->json('data');
    if ($rows === [] && ! g2As(fn () => DB::selectOne("select 1 as ok from feature_flags where module_code = 'PTR' and mode in ('enabled', 'read_only')"))) {
        $this->markTestSkipped('PTR no está en el plan de la empresa de prueba.');
    }
    expect(array_column($rows, 'id'))->toBe([$ids['mine']])->and($rows[0]['my_role'])->toBe('ejecutor');
});

it('el trabajador reporta un incidente desde la app y queda «Reportado» (ACC-04)', function () {
    [$w, $wh, $site] = g2Worker($this, '71230005');
    $home = $this->getJson('/api/v1/me/worker', $wh)->assertOk()->json('data');
    expect($home['worker']['site_id'])->toBe($site)->and($home['modules'])->toHaveKey('ACC');
    $ev = $this->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'incident', 'origin' => 'app', 'occurred_at' => now()->toIso8601String(),
        'site_id' => $site, 'description' => 'Se cayó una plancha cerca del almacén, sin lesionados'], $wh)->assertCreated()->json('data');
    expect($ev['status'])->toBe('reported');
});
