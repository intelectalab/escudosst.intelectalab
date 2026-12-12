<?php

// Mapa de riesgos (M-MAP): SCR-MAP-01 miniaturas y semáforo de coherencia con el IPERC; plano en PDF (§7 paso 1);
// mapa vigente de la sede para inducciones (CAP) y simulacros (SIM).

use Dompdf\Dompdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
});

it('lista los mapas con el semáforo de coherencia y devuelve el vigente de la sede', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('plano.png', 800, 600), 'module' => 'MAP'], $h)->json('data.id');
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'MAP-O', 'name' => 'Planta Semáforo'], $h)->json('data.id');
    $map = $this->postJson('/api/v1/records/MAP/risk_maps', ['site_id' => $site, 'title' => 'Nave S', 'plan_file_id' => $file], $h)->assertCreated()->json('data.id');

    $light = fn () => collect($this->getJson('/api/v1/map/overview', $h)->assertOk()->json('data'))->firstWhere('id', $map);
    expect($light())->toMatchArray(['coherence' => 'green', 'unmarked' => 0, 'plan_file_id' => $file, 'site_name' => 'Planta Semáforo']);

    $criteria = collect($this->getJson('/api/v1/records/IPC/iperc_matrices/options/risk_criteria_id?q=R.M.', $h)->json('data'))->first()['id'];
    $matrix = $this->postJson('/api/v1/records/IPC/iperc_matrices', ['code' => 'MAP-SEM', 'title' => 'Prensas', 'risk_criteria_id' => $criteria, 'site_id' => $site], $h)->json('data.id');
    $version = $this->getJson("/api/v1/ipc/matrices/{$matrix}/workspace", $h)->json('data.version_id');
    $row = $this->postJson('/api/v1/records/IPC/iperc_rows', ['iperc_version_id' => $version, 'activity' => 'Troquelado', 'task' => 'Alimentar prensa',
        'hazard' => 'Partes móviles', 'risk' => 'Atrapamiento', 'probability_detail' => ['exposed_people' => 2, 'procedures' => 2, 'training' => 2, 'exposure' => 3],
        'severity_value' => 2], $h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update iperc_versions set status = 'current', approved_at = now() where id = ?", [$version]);
    DB::update('update iperc_matrices set current_version_id = ? where id = ?', [$version, $matrix]);
    DB::update('update iperc_rows set is_significant = true where id = ?', [$row]);

    // Riesgo significativo sin pictograma ni justificación: rojo.
    expect($light())->toMatchArray(['coherence' => 'red', 'unmarked' => 1]);

    // Con el pictograma ligado a la fila: verde; si la fila se retira, ámbar (pictograma ligado a una fila retirada).
    $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'hazard', 'x_pct' => 20, 'y_pct' => 30, 'iperc_row_id' => $row], $h)->assertCreated();
    expect($light()['coherence'])->toBe('green');
    DB::update("update iperc_versions set status = 'obsolete' where id = ?", [$version]);
    expect($light())->toMatchArray(['coherence' => 'amber', 'stale' => 1]);

    // Mapa vigente de la sede (enlace desde inducciones y simulacros).
    expect($this->getJson("/api/v1/map/current?site_id={$site}", $h)->assertOk()->json('data'))->toBeNull();
    DB::update("update risk_maps set status = 'effective' where id = ?", [$map]);
    expect($this->getJson("/api/v1/map/current?site_id={$site}", $h)->assertOk()->json('data.id'))->toBe($map);
});

it('acepta el plano en PDF y dibuja su primera página como imagen', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $dompdf = new Dompdf;
    $dompdf->loadHtml('<h1>Plano de la nave</h1><div style="border:2px solid #000;width:400px;height:300px"></div>');
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
    $pdf = UploadedFile::fake()->createWithContent('plano.pdf', $dompdf->output());
    $file = $this->post('/api/v1/files', ['file' => $pdf, 'module' => 'MAP'], $h)->assertCreated()->json('data');
    expect($file['mime_type'])->toBe('application/pdf');
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'MAP-P', 'name' => 'Planta PDF'], $h)->json('data.id');
    $this->postJson('/api/v1/records/MAP/risk_maps', ['site_id' => $site, 'title' => 'Nave PDF', 'plan_file_id' => $file['id']], $h)->assertCreated();

    $res = $this->get("/api/v1/files/{$file['id']}/preview?w=320", $h)->assertOk();
    expect($res->headers->get('Content-Type'))->toBe('image/png');
    $size = getimagesizefromstring($res->getContent());
    expect($size[0])->toBe(320)->and($size[1])->toBeLessThan(320);

    // Una imagen se entrega tal cual.
    $img = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('plano.png', 50, 40), 'module' => 'MAP'], $h)->json('data.id');
    expect($this->get("/api/v1/files/{$img}/preview", $h)->assertOk()->headers->get('Content-Type'))->toBe('image/png');
});

it('§9: el mapa usa los estados de la ficha (vigente → reemplazado; vigente ↔ requiere revisión)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'MAP-E'.random_int(100, 999), 'name' => 'Planta Estados'], $h)->json('data.id');
    $new = function () use ($h, $site) {
        $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('plano.png', 400, 300), 'module' => 'MAP'], $h)->json('data.id');

        return $this->postJson('/api/v1/records/MAP/risk_maps', ['site_id' => $site, 'title' => 'Nave E', 'plan_file_id' => $file], $h)->assertCreated()->json('data.id');
    };
    $first = $new();
    $this->patchJson("/api/v1/records/MAP/risk_maps/{$first}", ['status' => 'approved'], $h)->assertOk();
    $this->patchJson("/api/v1/records/MAP/risk_maps/{$first}", ['status' => 'current'], $h)->assertStatus(422);
    $this->patchJson("/api/v1/records/MAP/risk_maps/{$first}", ['status' => 'effective'], $h)->assertOk()->assertJsonPath('data.status', 'effective');

    $second = $new();
    $this->patchJson("/api/v1/records/MAP/risk_maps/{$second}", ['status' => 'approved'], $h)->assertOk();
    $this->patchJson("/api/v1/records/MAP/risk_maps/{$second}", ['status' => 'effective'], $h)->assertOk();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select status from risk_maps where id = ?', [$first])->status)->toBe('superseded');

    DB::update("update risk_maps set status = 'review_required' where id = ?", [$second]);
    $this->patchJson("/api/v1/records/MAP/risk_maps/{$second}", ['status' => 'effective'], $h)->assertOk()->assertJsonPath('data.status', 'effective');
    expect($this->getJson("/api/v1/map/current?site_id={$site}", $h)->assertOk()->json('data.id'))->toBe($second);
});
