<?php

// M-INV: líder en la lista (SCR-INV-01), representante que es de verdad miembro del comité o el Supervisor SST (RN-INV-03)
// y plazo contado desde la ocurrencia del evento (RN-INV-04).

use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $this->site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
});

function invReady($t, string $occurred): array
{
    $ev = $t->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'disabling_accident', 'occurred_at' => $occurred, 'description' => 'Caída al mismo nivel', 'site_id' => $t->site], $t->h)
        ->assertCreated()->json('data.id');
    $inv = $t->getJson("/api/v1/records/INV/investigations?f[event_id]={$ev}", $t->h)->json('data.0.id');
    $w = fn ($dni, $n) => $t->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => $n, 'paternal_last_name' => 'Equipo'], $t->h)->json('data.id');

    return [$ev, $inv, $w];
}

it('cuenta el plazo desde la ocurrencia del evento y muestra al líder en la lista', function () {
    $occurred = now('America/Lima')->subDays(4)->setTime(9, 0);
    [, $inv, $w] = invReady($this, $occurred->toIso8601String());
    $days = (int) LegalParams::number('investigation_due_days', 10);
    $row = $this->getJson("/api/v1/records/INV/investigations/{$inv}", $this->h)->assertOk()->json('data');
    expect($row['due_on'])->toBe($occurred->copy()->addDays($days)->toDateString());

    // También al registrarla a mano desde un evento.
    $ev2 = $this->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'incident', 'occurred_at' => $occurred->toIso8601String(), 'description' => 'Resbalón', 'site_id' => $this->site], $this->h)->json('data.id');
    $manual = $this->postJson('/api/v1/records/INV/investigations', ['event_id' => $ev2, 'method' => 'cause_tree'], $this->h)->assertCreated()->json('data');
    expect($manual['due_on'])->toBe($occurred->copy()->addDays($days)->toDateString());

    $team = $this->postJson('/api/v1/records/INV/investigation_team', ['investigation_id' => $inv, 'worker_id' => $w('71717171', 'Lidia'), 'role' => 'leader'], $this->h)->assertCreated()->json('data.id');
    $list = collect($this->getJson('/api/v1/records/INV/investigations?per_page=100', $this->h)->json('data'))->firstWhere('id', $inv);
    expect($list['leader_name'])->toBe('Lidia Equipo');
    $this->deleteJson("/api/v1/records/INV/investigation_team/{$team}", [], $this->h)->assertSuccessful();
    expect($this->getJson("/api/v1/records/INV/investigations/{$inv}", $this->h)->json('data.leader_name'))->toBeNull();
});

it('no aprueba si el representante no es miembro activo del comité; con supervisor exige al Supervisor SST', function () {
    [, $inv, $w] = invReady($this, now()->subDay()->toIso8601String());
    $this->postJson('/api/v1/records/INV/investigation_team', ['investigation_id' => $inv, 'worker_id' => $w('72727271', 'Lider'), 'role' => 'leader'], $this->h)->assertCreated();
    $rep = $w('72727272', 'Rep');
    $this->postJson('/api/v1/records/INV/investigation_team', ['investigation_id' => $inv, 'worker_id' => $rep, 'role' => 'committee_representative'], $this->h)->assertCreated();
    $this->postJson('/api/v1/records/INV/investigation_causes', ['investigation_id' => $inv, 'cause_level' => 'immediate', 'cause_category' => 'unsafe_act', 'description' => 'Piso mojado'], $this->h)->assertCreated();
    $basic = $this->postJson('/api/v1/records/INV/investigation_causes', ['investigation_id' => $inv, 'cause_level' => 'basic', 'cause_category' => 'management_system',
        'description' => 'Sin programa de limpieza'], $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/acr/from/investigation_causes/{$basic}", ['title' => 'Programa de limpieza', 'responsible_user_id' => $this->me, 'due_on' => now()->addDays(5)->toDateString()], $this->h)->assertCreated();
    $body = ['status' => 'approved', 'conclusions' => 'Falta un programa de limpieza.'];

    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", $body, $this->h)
        ->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'miembro activo del comité'));

    // Empresa con Supervisor SST: el representante debe ser el supervisor designado.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update companies set sst_model = 'supervisor' where id = ?", [HUAYLAS_ID]);
    $sup = DB::selectOne("insert into committees (company_id, committee_type, name, status, period_start_on, period_end_on) values (?, 'supervisor', 'Supervisor SST', 'active', current_date, current_date + 730) returning id", [HUAYLAS_ID])->id;
    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", $body, $this->h)
        ->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'Supervisor de SST'));
    // Un integrante que ya dejó el cargo tampoco vale.
    DB::insert("insert into committee_members (company_id, committee_id, worker_id, representation, starts_on, ends_on, status) values (?, ?, ?, 'supervisor', current_date - 400, current_date - 10, 'ended')", [HUAYLAS_ID, $sup, $rep]);
    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", $body, $this->h)->assertStatus(422);
    DB::insert("insert into committee_members (company_id, committee_id, worker_id, representation, starts_on) values (?, ?, ?, 'supervisor', current_date)", [HUAYLAS_ID, $sup, $rep]);
    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", $body, $this->h)->assertOk();
});
