<?php

// M-CH5: SCR-CH5-01 calendario de charlas, RN-CH5-03 trabajadores de otras áreas con búsqueda, RN-CH5-05 cobertura acotada al turno
// y §11 registro de charlas también en PDF.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'CH5' and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function ch5Worker($t, string $site, string $area, string $name): string
{
    $id = $t->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(76000000, 76999999), 'first_name' => $name, 'paternal_last_name' => 'Turnos',
        'current_site_id' => $site, 'current_area_id' => $area], $t->h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update workers set current_site_id = ?, current_area_id = ? where id = ?', [$site, $area, $id]);
    DB::select("select set_config('app.company_id', '', false)");

    return $id;
}

it('busca trabajadores activos de otras áreas, acota la cobertura al turno y muestra la charla en el calendario y en el PDF', function () {
    $tag = random_int(10000, 99999);
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'CHT-'.$tag, 'name' => 'Sede turnos'], $this->h)->assertCreated()->json('data.id');
    $area = $this->postJson('/api/v1/records/TEN/areas', ['site_id' => $site, 'code' => 'T'.$tag, 'name' => 'Área turnos'], $this->h)->assertCreated()->json('data.id');
    $other = $this->postJson('/api/v1/records/TEN/areas', ['site_id' => $site, 'code' => 'O'.$tag, 'name' => 'Área vecina'], $this->h)->assertCreated()->json('data.id');
    $day = ch5Worker($this, $site, $area, 'Dia'.$tag);
    $night = ch5Worker($this, $site, $area, 'Noche'.$tag);
    $guest = ch5Worker($this, $site, $other, 'Invitado'.$tag);
    $gone = ch5Worker($this, $site, $other, 'Cesado'.$tag);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update workers set status = 'inactive' where id = ?", [$gone]);
    $pos = DB::selectOne("insert into positions (company_id, code, name) values (?, ?, 'Operario turnos') returning id", [HUAYLAS_ID, 'PT'.$tag])->id;
    $shiftA = DB::selectOne("insert into work_shifts (company_id, code, name, start_time, end_time, hours_per_day) values (?, ?, 'Día', '07:00', '15:00', 8) returning id", [HUAYLAS_ID, 'D'.$tag])->id;
    $shiftB = DB::selectOne("insert into work_shifts (company_id, code, name, start_time, end_time, hours_per_day) values (?, ?, 'Noche', '19:00', '07:00', 12) returning id", [HUAYLAS_ID, 'N'.$tag])->id;
    foreach ([[$day, $shiftA], [$night, $shiftB]] as [$w, $s]) {
        DB::insert('insert into worker_assignments (company_id, worker_id, site_id, area_id, position_id, work_shift_id, starts_on) values (?, ?, ?, ?, ?, ?, ?)',
            [HUAYLAS_ID, $w, $site, $area, $pos, $s, '2020-01-01']);
    }
    DB::select("select set_config('app.company_id', '', false)");

    // RN-CH5-03: la búsqueda trae activos de otras áreas, no los del área de la charla ni los inactivos.
    $found = collect($this->getJson('/api/v1/ch5/workers?q='.urlencode((string) $tag)."&exclude_area_id={$area}", $this->h)->assertOk()->json('data'))->pluck('id');
    expect($found)->toContain($guest)->not->toContain($gone)->not->toContain($day);
    expect($this->getJson('/api/v1/ch5/workers?q=a', $this->h)->assertOk()->json('data'))->toBe([]);

    // Precarga del área y del turno.
    expect(collect($this->getJson("/api/v1/ch5/area-workers?area_id={$area}&work_shift_id={$shiftA}", $this->h)->assertOk()->json('data'))->pluck('id')->all())->toBe([$day]);

    $r = $this->postJson('/api/v1/ch5/quick', ['topic' => 'Turno de día '.$tag, 'talk_on' => '2031-06-10', 'site_id' => $site, 'area_id' => $area, 'work_shift_id' => $shiftA,
        'worker_ids' => [$day, $guest]], $this->h)->assertCreated()->json('data');
    expect($r['attendees'])->toBe(2);
    $this->postJson('/api/v1/ch5/quick', ['topic' => 'Con cesado', 'talk_on' => '2031-06-10', 'site_id' => $site, 'area_id' => $area, 'worker_ids' => [$gone]], $this->h)
        ->assertStatus(422);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select work_shift_id from safety_talks where id = ?', [$r['id']])->work_shift_id)->toBe($shiftA);
    DB::update("update talk_attendances set method = 'qr_scan' where safety_talk_id = ?", [$r['id']]);
    DB::select("select set_config('app.company_id', '', false)");

    // RN-CH5-05: sin turno, 1 de 2 del área; con el turno de día, 1 de 1; con el de noche, 0 de 1.
    $all = collect($this->getJson('/api/v1/ch5/coverage?date=2031-06-10', $this->h)->assertOk()->json('data.areas'))->firstWhere('id', $area);
    expect($all['workers'])->toBe(2)->and($all['attended'])->toBe(1)->and($all['pct'])->toBe(50);
    $cov = $this->getJson("/api/v1/ch5/coverage?date=2031-06-10&work_shift_id={$shiftA}", $this->h)->assertOk()->json('data');
    expect(collect($cov['shifts'])->pluck('id'))->toContain($shiftA)->toContain($shiftB);
    $a = collect($cov['areas'])->firstWhere('id', $area);
    expect($a['workers'])->toBe(1)->and($a['attended'])->toBe(1)->and($a['pct'])->toBe(100);
    $b = collect($this->getJson("/api/v1/ch5/coverage?date=2031-06-10&work_shift_id={$shiftB}", $this->h)->json('data.areas'))->firstWhere('id', $area);
    expect($b['workers'])->toBe(1)->and($b['attended'])->toBe(0);
    $this->getJson('/api/v1/ch5/coverage?date=2031-06-10&work_shift_id=nada', $this->h)->assertStatus(422);

    // SCR-CH5-01: calendario del mes.
    $cal = $this->getJson('/api/v1/ch5/calendar?month=2031-06', $this->h)->assertOk()->json('data');
    $d = collect($cal['days'])->firstWhere('date', '2031-06-10');
    $talk = collect($d['talks'])->firstWhere('id', $r['id']);
    expect($talk['area'])->toBe('Área turnos')->and($talk['shift'])->toBe('Día')->and($talk['attendees'])->toBe(2)->and($talk['signed'])->toBe(2);
    $this->getJson('/api/v1/ch5/calendar?month=2031-13', $this->h)->assertStatus(400);

    // §11: el registro de charlas también en PDF.
    $pdf = $this->get('/api/v1/ch5/report.pdf?from=2031-06-01&to=2031-06-30', $this->h)->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and(substr($pdf->getContent(), 0, 4))->toBe('%PDF');
});
