<?php

// Normas de 2026: radiación solar en el IPERC, el programa y los protocolos médicos (ESC-IPC-06), descanso sentado (ESC-PSI-06),
// cláusula del RISST (ESC-RIS-04), teletrabajo (ESC-PSI-05) y monitoreo psicosocial ante el comité (ESC-PSI-04).

use App\Core\Auth\Permissions;
use App\Modules\IPC\Services\UvRadiation;
use App\Modules\PSI\PsychosocialMonitoring;
use App\Modules\PSI\StandingRest;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function n26As(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function n26Param(string $key, mixed $value): void
{
    n26As(fn () => DB::insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from, to_confirm) values (?, ?, ?, 'integer', 'Prueba', '2026-01-01', false)", [HUAYLAS_ID, $key, (string) $value]));
    cache()->flush();
}

beforeEach(function () {
    Event::listen(RequestHandled::class, fn () => app('auth')->forgetGuards());
    $GLOBALS['sus_tokens'] = [];
    n26As(fn () => DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('PSI', 'TRB', 'INS', 'IPC', 'PAS', 'RIS', 'COM', 'EMO', 'ACR', 'CAP') and deleted_at is null", [HUAYLAS_ID]));
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->uid = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $this->pos = $this->postJson('/api/v1/records/TEN/positions', ['code' => 'N26-'.random_int(1000, 99999), 'name' => 'Cajero N26'], $this->h)->assertCreated()->json('data.id');
});

afterEach(function () {
    app('auth')->forgetGuards();
    Permissions::flush();
    $GLOBALS['sus_tokens'] = [];
});

it('radiación solar: nivel obligatorio, rotación exigible con exposición alta, capacitación del puesto y exámenes', function () {
    $h = $this->h;
    $uv = n26As(fn () => UvRadiation::hazardId());
    expect($uv)->not->toBeNull();
    $criteria = collect($this->getJson('/api/v1/records/IPC/iperc_matrices/options/risk_criteria_id?q=R.M.', $h)->json('data'))->first()['id'];
    $m = $this->postJson('/api/v1/records/IPC/iperc_matrices', ['code' => 'N26-'.random_int(1000, 99999), 'title' => 'Campo', 'risk_criteria_id' => $criteria, 'position_id' => $this->pos], $h)->assertCreated()->json('data.id');
    $ws = fn () => $this->getJson("/api/v1/ipc/matrices/{$m}/workspace", $h)->assertOk()->json('data');
    $v = $ws()['version_id'];
    $body = ['iperc_version_id' => $v, 'position_id' => $this->pos, 'activity' => 'Riego', 'task' => 'Riego en campo', 'hazard_catalog_id' => $uv,
        'probability_detail' => ['exposed_people' => 1, 'procedures' => 1, 'training' => 1, 'exposure' => 1], 'severity_value' => 1];
    $row = $this->postJson('/api/v1/records/IPC/iperc_rows', $body, $h)->assertCreated()->json('data.id');
    $text = fn () => implode(' ', array_column($ws()['issues'], 'text'));
    expect($text())->toContain('nivel de exposición')->toContain('no sea EPP')->toContain('enlaza el EPP');
    expect($ws()['notices'])->toHaveCount(1);

    $this->patchJson("/api/v1/records/IPC/iperc_rows/{$row}", ['uv_exposure_level' => 'high'], $h)->assertOk();
    $rot = collect($ws()['rows'][0]['controls'])->firstWhere('requirement_key', 'ruv_rotation');
    expect($rot)->not->toBeNull();
    $this->deleteJson("/api/v1/records/IPC/iperc_controls/{$rot['id']}", [], $h)->assertStatus(409);
    // Si el nivel baja, la rotación que nadie asignó se retira; al volver a subir, vuelve una sola vez.
    $this->patchJson("/api/v1/records/IPC/iperc_rows/{$row}", ['uv_exposure_level' => 'low'], $h)->assertOk();
    expect($ws()['rows'][0]['controls'])->toBe([]);
    $this->patchJson("/api/v1/records/IPC/iperc_rows/{$row}", ['uv_exposure_level' => 'high'], $h)->assertOk();
    $this->patchJson("/api/v1/records/IPC/iperc_rows/{$row}", ['notes' => 'x'], $h)->assertOk();
    expect($ws()['rows'][0]['controls'])->toHaveCount(1);
    $rot = $ws()['rows'][0]['controls'][0]['id'];
    $this->patchJson("/api/v1/records/IPC/iperc_controls/{$rot}", ['responsible_user_id' => $this->uid], $h)->assertOk();
    $ppe = n26As(fn () => DB::selectOne("insert into ppe_items (company_id, code, name, category, is_active) values (?, ?, 'Bloqueador solar', 'other', true) returning id", [HUAYLAS_ID, 'N26-'.random_int(1000, 99999)])->id);
    $this->postJson('/api/v1/records/IPC/iperc_controls', ['iperc_row_id' => $row, 'hierarchy' => 'ppe', 'description' => 'Bloqueador solar', 'ppe_item_id' => $ppe, 'responsible_user_id' => $this->uid], $h)->assertCreated();
    expect($text())->not->toContain('radiación')->not->toContain('nivel de exposición');

    // Al quedar vigente: la capacitación entra a la matriz del puesto y el puesto pide los dos exámenes.
    n26As(function () use ($v, $m) {
        DB::update("update iperc_versions set status = 'current' where id = ?", [$v]);
        DB::update('update iperc_matrices set current_version_id = ? where id = ?', [$v, $m]);
        auth()->setUser(App\Models\User::findOrFail($this->uid));
        UvRadiation::requireTraining($v);
        UvRadiation::requireTraining($v);
        expect((int) DB::selectOne('select count(*) as n from position_training_requirements where position_id = ? and deleted_at is null', [$this->pos])->n)->toBe(1);
    });
    app('auth')->forgetGuards();
    $p = collect($this->getJson('/api/v1/emo/protocols', $h)->assertOk()->json('data.positions'))->firstWhere('id', $this->pos);
    expect(array_column($p['required_exams'], 'name'))->toBe(['Evaluación dermatológica', 'Evaluación oftalmológica'])->and($p['required_exams'][0]['months'])->toBeNull();
});

it('actividad al aire libre: dentro de la franja restringida de la sede pide reprogramar o justificar', function () {
    $h = $this->h;
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'N26-'.random_int(100, 9999), 'name' => 'Sede Sierra', 'natural_region' => 'highlands'], $h)->assertCreated()->json('data.id');
    $prog = $this->postJson('/api/v1/records/PAS/annual_programs', ['year' => 2041, 'title' => 'Programa 2041'], $h)->assertCreated()->json('data.id');
    $a = ['program_id' => $prog, 'title' => 'Simulacro en campo', 'planned_months' => [3], 'site_id' => $site, 'is_outdoor' => true];
    $url = '/api/v1/records/PAS/program_activities';
    $this->postJson($url, $a, $h)->assertStatus(422)->assertJsonValidationErrors('starts_at_time');
    $this->postJson($url, $a + ['starts_at_time' => '09:00', 'ends_at_time' => '08:00'], $h)->assertStatus(422)->assertJsonValidationErrors('ends_at_time');
    // En la Sierra la franja empieza a las 09:00; 09:15 a 09:45 estaría fuera de la general.
    $this->postJson($url, $a + ['starts_at_time' => '09:15', 'ends_at_time' => '09:45'], $h)->assertStatus(422)->assertJsonValidationErrors('uv_justification');
    $this->postJson($url, $a + ['starts_at_time' => '07:00', 'ends_at_time' => '09:00'], $h)->assertCreated();
    $id = $this->postJson($url, $a + ['starts_at_time' => '09:15', 'ends_at_time' => '09:45', 'uv_justification' => 'Lo fija Defensa Civil'], $h)->assertCreated()->json('data.id');
    $this->patchJson("{$url}/{$id}", ['uv_justification' => ''], $h)->assertStatus(422);
});

it('descanso sentado: el esquema por puesto, la verificación con hallazgo descrito y el estado en incumplimiento', function () {
    $h = $this->h;
    $u = '/api/v1/psi/standing-rest';
    $b = ['position_id' => $this->pos, 'assessed_on' => now('America/Lima')->toDateString(), 'standing_hours' => 6];
    $state = fn () => collect($this->getJson($u, $h)->assertOk()->json('data.positions'))->firstWhere('id', $this->pos);
    expect($state()['state'])->toBe('undeclared')->and($this->getJson($u, $h)->json('data.deadline'))->toBe('2027-07-04');
    $this->postJson($u, $b, $h)->assertStatus(422)->assertJsonValidationErrors('mode');
    $this->postJson($u, $b + ['mode' => 'rotating', 'seats' => 2], $h)->assertStatus(422)->assertJsonValidationErrors('rotation_rule');
    $this->postJson($u, $b + ['mode' => 'exempt', 'exempt_reason' => 'safety', 'exempt_detail' => 'Horno'], $h)->assertStatus(422)->assertJsonValidationErrors('equivalent_measures');
    // No se crea desde el formulario general ni cuenta como evaluación ergonómica.
    $this->postJson('/api/v1/records/PSI/ergonomic_assessments', ['position_id' => $this->pos, 'method' => 'standing_rest_32721', 'assessed_on' => '2026-12-01'], $h)->assertStatus(422)->assertJsonValidationErrors('method');
    $this->postJson($u, $b + ['mode' => 'rotating', 'seats' => 2, 'rotation_rule' => 'Cada 40 minutos'], $h)->assertCreated();
    expect($state()['state'])->toBe('unverified');
    $rep = collect($this->getJson('/api/v1/psi/ergonomics/report', $h)->assertOk()->json('data.positions'))->firstWhere('position_id', $this->pos);
    expect($rep['method'] ?? null)->toBeNull();

    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'N26-'.random_int(100, 9999), 'name' => 'Tienda'], $h)->json('data.id');
    $this->postJson("{$u}/{$this->pos}/inspection", ['scheduled_on' => '2026-12-28'], $h)->assertStatus(422);
    $ins = $this->postJson("{$u}/{$this->pos}/inspection", ['scheduled_on' => '2026-12-28', 'site_id' => $site], $h)->assertCreated()->json('data.id');
    $run = $this->getJson("/api/v1/ins/inspections/{$ins}/checklist", $h)->assertOk()->json('data');
    expect($run['items'])->toHaveCount(4);
    $ans = array_map(fn ($i, $k) => ['item_id' => $i['id'], 'answer' => $k === 0 ? 'no' : 'yes'], $run['items'], array_keys($run['items']));
    $this->postJson("/api/v1/ins/inspections/{$ins}/answers", ['answers' => $ans], $h)->assertOk();
    $this->postJson("/api/v1/ins/inspections/{$ins}/finish", [], $h)->assertStatus(422)->assertJsonStructure(['missing_comment']);
    $ans[0]['comment'] = 'Solo hay un asiento para cinco personas';
    $this->postJson("/api/v1/ins/inspections/{$ins}/answers", ['answers' => $ans], $h)->assertOk();
    $this->postJson("/api/v1/ins/inspections/{$ins}/finish", [], $h)->assertOk();
    expect($state()['state'])->toBe('non_compliant');
    $norms = $this->getJson('/api/v1/dsh/home', $h)->assertOk()->json('data.role.norms');
    expect(array_column($norms ?? [], 'key'))->toContain('chair_findings');

    n26As(fn () => DB::update("update findings set status = 'resolved' where inspection_id = ?", [$ins]));
    expect($state()['state'])->toBe('compliant');
});

it('el reglamento exige la cláusula de la Ley 32721 y se marca en rojo cuando el plazo venció', function () {
    $h = $this->h;
    $sections = $this->getJson('/api/v1/ris/overview', $h)->assertOk()->json('data.sections');
    expect($sections)->toContain(StandingRest::CLAUSE);
    $v = $this->postJson('/api/v1/records/RIS/risst_versions', ['title' => 'RISST N26', 'content_html' => '<p>Reglamento</p>'], $h)->assertCreated()->json('data.id');
    $old = array_values(array_diff($sections, [StandingRest::CLAUSE]));
    $this->patchJson("/api/v1/records/RIS/risst_versions/{$v}", ['content_outline' => $old, 'status' => 'submitted'], $h)->assertStatus(422)->assertJsonValidationErrors('content_outline');
    n26As(function () use ($v, $old) {
        DB::update("update risst_versions set status = 'obsolete' where status = 'effective'");
        DB::update("update risst_versions set status = 'effective', effective_on = current_date, content_outline = ?::jsonb where id = ?", [json_encode($old), $v]);
        expect(StandingRest::clausePresent())->toBeFalse()->and(StandingRest::gaps(false, true))->toBe([]);
    });
    $this->travelTo('2027-07-05 12:00:00');
    n26As(fn () => expect(StandingRest::gaps(false, true)[0]['tone'])->toBe('red'));
    $this->travelBack();
    n26As(function () use ($v, $sections) {
        DB::update('update risst_versions set content_outline = ?::jsonb where id = ?', [json_encode($sections), $v]);
        expect(StandingRest::clausePresent())->toBeTrue();
    });
});

it('teletrabajo: instrucción antes del formulario, aviso mínimo de la visita y acción con riesgo alto', function () {
    $h = $this->h;
    $wid = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '74747474', 'first_name' => 'Tele', 'paternal_last_name' => 'Trabajo'], $h)->assertCreated()->json('data.id');
    $code = $this->postJson("/api/v1/trb/workers/{$wid}/app-access", [], $h)->assertCreated()->json('data.code');
    $w = authHeaders($this->postJson('/api/v1/auth/worker/activate', ['dni' => '74747474', 'code' => $code, 'pin' => '482613', 'pin_confirmation' => '482613', 'device_uid' => 'wdev-tele'])->assertCreated()->json('token'), HUAYLAS_ID);
    Permissions::flush();
    $form = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('ficha.pdf', "%PDF-1.4\n%x\n"), 'module' => 'PSI'], $h)->assertCreated()->json('data.id');
    $body = ['worker_ids' => [$wid], 'instruction' => 'Mide tu mesa y tu silla y responde cada punto.', 'form_file_id' => $form];
    $this->postJson('/api/v1/psi/telework', $body, $h)->assertCreated()->assertJsonPath('data.created', 1);
    $this->postJson('/api/v1/psi/telework', $body, $h)->assertCreated()->assertJsonPath('data.created', 0);
    $id = $this->getJson('/api/v1/psi/telework', $h)->assertOk()->json('data.items.0.id');

    Permissions::flush();
    expect(array_column($this->getJson('/api/v1/me/worker/pending', $w)->assertOk()->json('data'), 'kind'))->toContain('telework');
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('lleno.pdf', "%PDF-1.4\n%y\n")], $w)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/me/worker/telework/{$id}/submit", ['file_id' => $file], $w)->assertStatus(409);
    $this->postJson("/api/v1/me/worker/telework/{$id}/instructed", [], $w)->assertOk();
    $this->get("/api/v1/me/worker/telework/{$id}/form", $w)->assertOk();
    $this->postJson("/api/v1/me/worker/telework/{$id}/submit", ['file_id' => $form], $w)->assertStatus(422);
    $this->postJson("/api/v1/me/worker/telework/{$id}/submit", ['file_id' => $file], $w)->assertOk();
    foreach (['psi/telework', 'psi/standing-rest'] as $u) {
        $this->getJson("/api/v1/{$u}", $w)->assertForbidden();
    }
    $this->postJson("/api/v1/psi/telework/{$id}/close", ['risk_level' => 'low', 'findings' => 'x'], $w)->assertForbidden();

    Permissions::flush();
    $this->postJson("/api/v1/psi/telework/{$id}/visit", ['mode' => 'digital', 'scheduled_at' => now('America/Lima')->addHours(20)->format('Y-m-d\TH:i')], $h)->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
    $this->postJson("/api/v1/psi/telework/{$id}/visit", ['mode' => 'digital', 'scheduled_at' => now('America/Lima')->addHours(60)->format('Y-m-d\TH:i')], $h)->assertOk();
    $this->postJson("/api/v1/psi/telework/{$id}/close", ['risk_level' => 'high', 'findings' => 'Silla sin respaldo'], $h)->assertStatus(422)->assertJsonValidationErrors(['responsible_user_id', 'due_on']);
    $ac = $this->postJson("/api/v1/psi/telework/{$id}/close", ['risk_level' => 'high', 'findings' => 'Silla sin respaldo', 'responsible_user_id' => $this->uid, 'due_on' => now()->addDays(20)->toDateString()], $h)
        ->assertOk()->json('data.corrective_action_id');
    expect($ac)->not->toBeNull()->and($this->getJson('/api/v1/psi/telework', $h)->json('data.items.0.state'))->toBe('closed');
});

it('monitoreo psicosocial: se presenta en una sesión del comité, queda en el acta, crea medidas y avisa cuando toca', function () {
    $h = $this->h;
    [$s, $meeting] = n26As(function () {
        DB::update("update companies set sst_model = 'committee' where id = ?", [HUAYLAS_ID]);
        $s = DB::selectOne("insert into psychosocial_surveys (company_id, title, instrument, starts_on, ends_on, questions, results, status) values (?, 'Monitoreo N26', 'custom', current_date - 20, current_date - 5, '{}', '{\"responses\": 7, \"min_group\": 5}', 'closed') returning id", [HUAYLAS_ID])->id;
        $c = DB::selectOne("select id from committees where deleted_at is null limit 1")?->id
            ?? DB::selectOne("insert into committees (company_id, committee_type, name, period_start_on, period_end_on) values (?, 'committee', 'Comité N26', current_date - 10, current_date + 700) returning id", [HUAYLAS_ID])->id;
        $m = DB::selectOne("insert into committee_meetings (company_id, committee_id, held_at, status, quorum_reached) values (?, ?, now(), 'held', true) returning id", [HUAYLAS_ID, $c])->id;

        return [$s, $m];
    });
    $url = "/api/v1/records/PSI/psychosocial_surveys/{$s}";
    $this->patchJson($url, ['status' => 'reported'], $h)->assertStatus(422)->assertJsonValidationErrors('committee_meeting_id');
    expect(array_column($this->getJson("/api/v1/psi/surveys/{$s}/follow-up", $h)->assertOk()->json('data.meetings'), 'id'))->toContain($meeting);
    $this->patchJson($url, ['status' => 'reported', 'committee_meeting_id' => $meeting], $h)->assertOk();
    $minutes = n26As(fn () => DB::select('select number, description, status from meeting_agreements where meeting_id = ?', [$meeting]));
    expect($minutes)->toHaveCount(1)->and($minutes[0]->description)->toContain('Monitoreo N26')->and($minutes[0]->status)->toBe('fulfilled');
    $this->postJson("/api/v1/psi/surveys/{$s}/actions", ['title' => 'Revisar turnos'], $h)->assertStatus(422);
    $this->postJson("/api/v1/psi/surveys/{$s}/actions", ['title' => 'Revisar turnos', 'responsible_user_id' => $this->uid, 'due_on' => now()->addDays(30)->toDateString()], $h)->assertCreated();
    $f = $this->getJson("/api/v1/psi/surveys/{$s}/follow-up", $h)->assertOk()->json('data');
    expect($f['actions'])->toHaveCount(1)->and($f['monitoring']['months'])->toBeNull()->and($f['monitoring']['due'])->toBeNull();

    n26Param('psychosocial.monitoring_months', 12);
    n26As(function () {
        $due = PsychosocialMonitoring::status()['due'];
        expect($due)->toBe(now('America/Lima')->addMonthsNoOverflow(12)->toDateString());
        $year = (int) substr($due, 0, 4);
        $p = DB::selectOne("select id from annual_programs where year = ? and status in ('approved', 'in_execution') and deleted_at is null limit 1", [$year])?->id
            ?? DB::selectOne("insert into annual_programs (company_id, year, title, status) values (?, ?, 'Programa N26', 'approved') returning id", [HUAYLAS_ID, $year])->id;
        PsychosocialMonitoring::schedule($due);
        PsychosocialMonitoring::schedule($due);
        expect((int) DB::selectOne('select count(*) as n from program_activities where program_id = ? and title = ?', [$p, PsychosocialMonitoring::ACTIVITY])->n)->toBe(1);
    });
});
