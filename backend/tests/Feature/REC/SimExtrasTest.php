<?php

// M-SIM: conteo por zona segura con las zonas del mapa vigente de la sede (SCR-SIM-02, M-MAP §11), calendario por sede (SCR-SIM-01)
// y estado de capacitación de cada brigadista (SCR-SIM-04, RN-SIM-03).

use App\Core\Auth\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('SIM', 'MAP') and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

it('cuenta personas por zona segura con los puntos de reunión del mapa vigente y lista el calendario por sede', function () {
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'SIMZ-'.random_int(1000, 99999), 'name' => 'Sede zonas'], $this->h)->assertCreated()->json('data.id');
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('plano.png', 400, 300), 'module' => 'MAP'], $this->h)->json('data.id');
    $map = $this->postJson('/api/v1/records/MAP/risk_maps', ['site_id' => $site, 'title' => 'Planta', 'plan_file_id' => $file], $this->h)->assertCreated()->json('data.id');
    foreach ([['Zona A', 10], ['Zona B', 80]] as [$label, $x]) {
        $this->postJson('/api/v1/records/MAP/risk_map_markers', ['risk_map_id' => $map, 'marker_type' => 'assembly_point', 'x_pct' => $x, 'y_pct' => 50, 'label' => $label], $this->h)->assertCreated();
    }
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update risk_maps set status = 'effective' where id = ?", [$map]);
    DB::select("select set_config('app.company_id', '', false)");

    $drill = $this->postJson('/api/v1/records/SIM/drills', ['title' => 'Sismo zonas', 'drill_type' => 'earthquake', 'site_id' => $site, 'scheduled_at' => '2031-05-10T10:00:00-05:00'], $this->h)
        ->assertCreated()->json('data.id');
    $g = $this->getJson("/api/v1/sim/drills/{$drill}/run", $this->h)->assertOk()->json('data');
    expect($g['zones'])->toBe(['Zona A', 'Zona B'])->and($g['map_id'])->toBe($map)->and($g['drill']['site_id'])->toBe($site)->and($g['zone_counts'])->toBe([]);

    $this->postJson("/api/v1/sim/drills/{$drill}/run", ['alarm_time' => '2031-05-10T10:00:00-05:00', 'evacuation_complete_time' => '2031-05-10T10:03:00-05:00',
        'zone_counts' => [['zone' => 'Zona A', 'count' => -1]]], $this->h)->assertStatus(422);
    $r = $this->postJson("/api/v1/sim/drills/{$drill}/run", ['alarm_time' => '2031-05-10T10:00:00-05:00', 'evacuation_complete_time' => '2031-05-10T10:03:00-05:00',
        'zone_counts' => [['zone' => 'Zona A', 'count' => 12], ['zone' => 'Zona B', 'count' => 7], ['zone' => 'Zona A', 'count' => 1]]], $this->h)->assertOk()->json('data');
    expect($r['zone_counts'])->toBe([['zone' => 'Zona A', 'count' => 13], ['zone' => 'Zona B', 'count' => 7]]);

    $cal = $this->getJson("/api/v1/sim/calendar?year=2031&site_id={$site}", $this->h)->assertOk()->json('data');
    expect($cal['year'])->toBe(2031)->and($cal['drills'])->toHaveCount(1)
        ->and($cal['drills'][0])->toMatchArray(['id' => $drill, 'site_name' => 'Sede zonas', 'status' => 'executed', 'evacuation_time_seconds' => 180]);
    expect($this->getJson("/api/v1/sim/calendar?year=2030&site_id={$site}", $this->h)->assertOk()->json('data.drills'))->toBe([]);
});

it('muestra cada brigadista con su estado de capacitación de brigada', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
    $tr = DB::selectOne("insert into trainings (company_id, title, training_type) values (?, 'Brigada primeros auxilios', 'drill_training') returning id", [HUAYLAS_ID])->id;
    $b = DB::selectOne("insert into brigades (company_id, site_id, brigade_type, name, status) values (?, ?, 'first_aid', 'Brigada PA estado', 'inactive') returning id", [HUAYLAS_ID, $site])->id;
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    $ok = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(70000000, 70999999), 'first_name' => 'Ana', 'paternal_last_name' => 'Vigente'], $this->h)->json('data.id');
    $no = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(71000000, 71999999), 'first_name' => 'Luis', 'paternal_last_name' => 'Vencido'], $this->h)->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    foreach ([[$ok, 300], [$no, -1]] as [$w, $days]) {
        DB::insert("insert into training_certificates (company_id, worker_id, training_id, certificate_code, verification_code, holder_name, course_title, issued_on, expires_on, status, validated_by, validated_at)
                    values (?, ?, ?, ?, ?, 'X', 'Brigada', current_date - 30, current_date + ?::int, 'validated', ?, now())",
            [HUAYLAS_ID, $w, $tr, sprintf('BRS-%s-%06d', date('Y'), random_int(1, 999999)), strtoupper(bin2hex(random_bytes(8))), $days, $me]);
    }
    DB::insert("insert into brigade_members (company_id, brigade_id, worker_id, role, training_id) values (?, ?, ?, 'leader', ?), (?, ?, ?, 'member', ?)",
        [HUAYLAS_ID, $b, $ok, $tr, HUAYLAS_ID, $b, $no, $tr]);
    DB::select("select set_config('app.company_id', '', false)");

    $brig = collect($this->getJson("/api/v1/sim/brigades?site_id={$site}", $this->h)->assertOk()->json('data'))->firstWhere('id', $b);
    expect($brig['members'])->toHaveCount(2)
        ->and($brig['members'][0])->toMatchArray(['worker_id' => $ok, 'role' => 'leader', 'trained' => true, 'training' => 'Brigada primeros auxilios'])
        ->and($brig['members'][1])->toMatchArray(['worker_id' => $no, 'role' => 'member', 'trained' => false]);
});
