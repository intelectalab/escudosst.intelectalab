<?php

// M-MAP RN-MAP-07: biblioteca controlada de pictogramas (NTP 399.010-1). La carga el Dueño de la plataforma; con pictogramas
// activos con imagen para un tipo, el marcador de ese tipo elige solo de ella. Sin biblioteca siguen los pictogramas del sistema.
// Las escrituras de la plataforma van por su conexión (fuera de la transacción de la prueba): se limpian al final.
// Se usa el tipo «warning» para no cruzarse con otras pruebas que crean marcadores de peligro.

use App\Core\Auth\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('el Dueño carga pictogramas y el marcador de ese tipo elige solo de la biblioteca', function () {
    $admin = authHeaders(tokenFor(ADMIN_EMAIL)) + ['Accept' => 'application/json'];
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $code = 'T-'.strtoupper(bin2hex(random_bytes(3)));
    // Cambia de usuario entre la plataforma y la empresa (el guardia recuerda al último).
    $sw = function () {
        app('auth')->forgetGuards();
        Permissions::flush();
    };
    try {
        $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('plano.png', 400, 300), 'module' => 'MAP'], $h)->json('data.id');
        $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'MAP-B', 'name' => 'Planta Biblioteca'], $h)->json('data.id');
        $map = $this->postJson('/api/v1/records/MAP/risk_maps', ['site_id' => $site, 'title' => 'Nave B', 'plan_file_id' => $file], $h)->assertCreated()->json('data.id');
        // Sin biblioteca para el tipo: pictograma del sistema.
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'warning', 'x_pct' => 10, 'y_pct' => 10], $h)->assertCreated();

        // Sin imagen todavía no cuenta como biblioteca.
        $sw();
        $id = $this->post('/api/v1/internal/catalogs/map-pictograms', ['ntp_code' => $code, 'name' => 'Riesgo eléctrico', 'marker_type' => 'warning'], $admin)->assertCreated()->json('data.id');
        $sw();
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'warning', 'x_pct' => 20, 'y_pct' => 20], $h)->assertCreated();
        expect(collect($this->getJson('/api/v1/map/pictograms', $h)->assertOk()->json('data'))->pluck('ntp_code'))->not->toContain($code);

        $sw();
        $this->post("/api/v1/internal/catalogs/map-pictograms/{$id}", ['image' => UploadedFile::fake()->image('ntp.png', 64, 64)], $admin)->assertOk();
        expect(collect($this->getJson('/api/v1/internal/catalogs/map-pictograms', $admin)->assertOk()->json('data'))->firstWhere('id', $id))
            ->toMatchArray(['ntp_code' => $code, 'has_image' => true, 'is_active' => true]);
        $sw();
        expect(collect($this->getJson('/api/v1/map/pictograms', $h)->assertOk()->json('data'))->firstWhere('id', $id)['ntp_code'])->toBe($code);
        expect($this->get("/api/v1/map/pictograms/{$id}/image", $h)->assertOk()->headers->get('Content-Type'))->toBe('image/png');

        // Con biblioteca: el marcador de ese tipo exige un código de ella.
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'warning', 'x_pct' => 30, 'y_pct' => 30], $h)
            ->assertStatus(422)->assertJsonValidationErrors('pictogram_code');
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'warning', 'x_pct' => 30, 'y_pct' => 30, 'pictogram_code' => 'OTRO'], $h)
            ->assertStatus(422)->assertJsonValidationErrors('pictogram_code');
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'warning', 'x_pct' => 30, 'y_pct' => 30, 'pictogram_code' => $code], $h)
            ->assertCreated();

        // Código repetido y empresa sin permiso para cargar.
        $sw();
        $this->post('/api/v1/internal/catalogs/map-pictograms', ['ntp_code' => strtolower($code), 'name' => 'Otro', 'marker_type' => 'warning'], $admin)->assertStatus(422);
        $sw();
        $this->post('/api/v1/internal/catalogs/map-pictograms', ['ntp_code' => 'X-1', 'name' => 'X', 'marker_type' => 'warning'], $h + ['Accept' => 'application/json'])->assertForbidden();

        // Desactivado deja de exigirse.
        $sw();
        $this->post("/api/v1/internal/catalogs/map-pictograms/{$id}", ['is_active' => '0'], $admin)->assertOk();
        $sw();
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'warning', 'x_pct' => 40, 'y_pct' => 40], $h)->assertCreated();
    } finally {
        DB::connection('pgsql_owner')->delete('delete from map_pictograms where ntp_code ilike ?', [$code]);
    }
});
