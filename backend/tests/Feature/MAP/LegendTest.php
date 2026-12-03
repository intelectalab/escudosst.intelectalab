<?php

// Mapa de riesgos (M-MAP): leyenda de la vista principal y del afiche con ubicación, tipo y fila IPERC vinculada.

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
});

it('devuelve la leyenda con la ubicación y el IPERC vinculado de cada pictograma', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('plano.png', 800, 600), 'module' => 'MAP'], $h)->json('data.id');
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'MAP-L', 'name' => 'Planta Leyenda'], $h)->json('data.id');
    $map = $this->postJson('/api/v1/records/MAP/risk_maps', ['site_id' => $site, 'title' => 'Nave 1', 'floor_label' => 'Piso 1', 'plan_file_id' => $file], $h)
        ->assertCreated()->json('data.id');

    $criteria = collect($this->getJson('/api/v1/records/IPC/iperc_matrices/options/risk_criteria_id?q=R.M.', $h)->json('data'))->first()['id'];
    $matrix = $this->postJson('/api/v1/records/IPC/iperc_matrices', ['code' => 'MAP-IPC', 'title' => 'Prensas', 'risk_criteria_id' => $criteria], $h)->json('data.id');
    $version = $this->getJson("/api/v1/ipc/matrices/{$matrix}/workspace", $h)->json('data.version_id');
    $row = $this->postJson('/api/v1/records/IPC/iperc_rows', ['iperc_version_id' => $version, 'activity' => 'Troquelado', 'task' => 'Alimentar prensa',
        'hazard' => 'Partes móviles', 'risk' => 'Atrapamiento', 'probability_detail' => ['exposed_people' => 2, 'procedures' => 2, 'training' => 2, 'exposure' => 3],
        'severity_value' => 2], $h)->assertCreated()->json('data.id');
    // RN-MAP-01: el peligro se liga a una fila del IPERC vigente.
    \Illuminate\Support\Facades\DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    \Illuminate\Support\Facades\DB::update("update iperc_versions set status = 'current', approved_at = now() where id = ?", [$version]);
    \Illuminate\Support\Facades\DB::update('update iperc_matrices set current_version_id = ? where id = ?', [$version, $matrix]);

    \Illuminate\Support\Facades\DB::insert("insert into iperc_controls (company_id, iperc_row_id, hierarchy, description, status) values (?, ?, 'engineering', 'Guarda fija en la prensa', 'existing')", [HUAYLAS_ID, $row]);
    $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'hazard', 'x_pct' => 20, 'y_pct' => 30, 'label' => 'Riesgo mecánico',
        'iperc_row_id' => $row], $h)->assertCreated();
    // RN-MAP-08: el extintor vencido se marca para pintarlo en rojo también en el teléfono y en el afiche.
    $eq = \Illuminate\Support\Facades\DB::selectOne("insert into emergency_equipment (company_id, code, equipment_type, site_id, next_recharge_on) values (?, 'EXT-V', 'fire_extinguisher', ?, current_date - 3) returning id", [HUAYLAS_ID, $site])->id;
    $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'fire', 'x_pct' => 70, 'y_pct' => 70, 'label' => 'Extintor',
        'emergency_equipment_id' => $eq], $h)->assertCreated();

    $d = $this->getJson("/api/v1/map/maps/{$map}/legend", $h)->assertOk()->json('data');
    expect($d['map']['place'])->toBe('Planta Leyenda · Piso 1')->and($d['markers'])->toHaveCount(2);
    $hz = collect($d['markers'])->firstWhere('marker_type', 'hazard');
    expect($hz['location'])->toBe('Planta Leyenda · Piso 1')
        ->and($hz['iperc']['matrix_code'])->toBe('MAP-IPC')
        ->and($hz['iperc']['row_number'])->toBe(1)
        ->and($hz['iperc']['hazard'])->toBe('Partes móviles')
        ->and($hz['iperc']['stale'])->toBeFalse()
        // SCR-MAP-04: al tocar el marcador se ven también los controles.
        ->and($hz['iperc']['controls'][0])->toMatchArray(['hierarchy' => 'engineering', 'label' => 'Control de ingeniería', 'description' => 'Guarda fija en la prensa']);
    $fire = collect($d['markers'])->firstWhere('marker_type', 'fire');
    expect($fire['iperc'])->toBeNull()->and($fire['equipment'])->toMatchArray(['code' => 'EXT-V', 'expired' => true]);

    $this->getJson('/api/v1/map/maps/00000000-0000-7000-8000-000000000000/legend', $h)->assertNotFound();
});
