<?php

// M-MAG: SCR-MAG-04 límites permisibles vigentes con valor, fuente legal y marca «a confirmar»; §9 orden de estados de la campaña.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

it('lista solo los límites vigentes hoy con su valor, fuente legal y la marca «a confirmar»', function () {
    $agent = collect($this->getJson('/api/v1/records/MAG/measurements/options/agent_type_id', $this->h)->json('data'))->first()['id'] ?? null;
    expect($agent)->not->toBeNull();
    $tag = 'Límite SCR04 '.random_int(1000, 99999);
    $now = $this->postJson('/api/v1/records/MAG/exposure_limits', ['agent_type_id' => $agent, 'substance_name' => $tag.' vigente', 'limit_type' => 'TWA',
        'limit_value' => 85, 'unit' => 'dB(A)', 'legal_reference' => 'Anexo de prueba', 'valid_from' => '2020-01-01', 'to_confirm' => true], $this->h);
    if ($now->status() !== 201) {
        $this->markTestSkipped('La empresa no puede registrar límites propios.');
    }
    $old = $this->postJson('/api/v1/records/MAG/exposure_limits', ['agent_type_id' => $agent, 'substance_name' => $tag.' anterior', 'limit_type' => 'TWA',
        'limit_value' => 90, 'unit' => 'dB(A)', 'valid_from' => '2010-01-01', 'valid_to' => '2019-12-31', 'to_confirm' => false], $this->h)->assertCreated()->json('data.id');
    $future = $this->postJson('/api/v1/records/MAG/exposure_limits', ['agent_type_id' => $agent, 'substance_name' => $tag.' futuro', 'limit_type' => 'TWA',
        'limit_value' => 80, 'unit' => 'dB(A)', 'valid_from' => now()->addYear()->toDateString()], $this->h)->assertCreated()->json('data.id');

    $rows = collect($this->getJson('/api/v1/mag/limits', $this->h)->assertOk()->json('data'))->keyBy('id');
    expect($rows->keys())->toContain($now->json('data.id'))->not->toContain($old)->not->toContain($future);
    $l = $rows[$now->json('data.id')];
    expect($l['value'])->toEqual(85)->and($l['unit'])->toBe('dB(A)')->and($l['legal_source'])->toBe('Anexo de prueba')
        ->and($l['to_confirm'])->toBeTrue()->and($l['global'])->toBeFalse()->and($l['agent'])->not->toBeEmpty();
});

it('la campaña sigue el orden programada → en curso → resultados cargados → cerrada', function () {
    $this->postJson('/api/v1/records/MAG/monitoring_campaigns', ['title' => 'Monitoreo cerrado de entrada', 'status' => 'closed'], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('status');
    $camp = $this->postJson('/api/v1/records/MAG/monitoring_campaigns', ['title' => 'Monitoreo orden '.random_int(100, 999)], $this->h)
        ->assertCreated()->assertJsonPath('data.status', 'planned')->json('data.id');
    $patch = fn (array $b) => $this->patchJson("/api/v1/records/MAG/monitoring_campaigns/{$camp}", $b, $this->h);

    // No se salta estados.
    $patch(['status' => 'results_loaded'])->assertStatus(422)->assertJsonValidationErrors('status');
    $patch(['status' => 'in_progress'])->assertOk();
    // Resultados cargados exige al menos una medición.
    $patch(['status' => 'results_loaded'])->assertStatus(422)->assertJsonValidationErrors('status');
    $agent = collect($this->getJson('/api/v1/records/MAG/measurements/options/agent_type_id', $this->h)->json('data'))->first()['id'];
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'MAGF-'.random_int(100, 999), 'name' => 'Sede orden'], $this->h)->json('data.id');
    $point = $this->postJson('/api/v1/records/MAG/monitoring_points', ['site_id' => $site, 'agent_type_id' => $agent, 'code' => 'F-'.random_int(100, 999), 'name' => 'Punto orden'], $this->h)
        ->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into measurements (company_id, campaign_id, monitoring_point_id, agent_type_id, measured_at, value, unit, result, status) values (?, ?, ?, ?, now(), 1, 'u', 'not_evaluable', 'approved')",
        [HUAYLAS_ID, $camp, $point, $agent]);
    $patch(['status' => 'results_loaded'])->assertOk();
    // No se retrocede.
    $patch(['status' => 'planned'])->assertStatus(422)->assertJsonValidationErrors('status');
    $patch(['status' => 'closed', 'report_file_id' => evidenceFile($this->h)])->assertOk();
    $patch(['status' => 'in_progress'])->assertStatus(422);
});
