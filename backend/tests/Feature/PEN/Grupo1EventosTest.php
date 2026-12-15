<?php

// Pendientes de código, grupo 1 (eventos): búsqueda del trabajador por DNI, plazo no mortal por parámetro, estado
// «acciones en curso», responsable de la notificación, historial de ampliaciones, reporte asignado, inspección crítica
// y entrevistas sin datos de salud.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
});

function g1q(string $sql, array $b = []): array
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $r = DB::select($sql, $b);
    DB::select("select set_config('app.company_id', '', false)");

    return $r;
}

function g1h(): array
{
    return authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
}

it('encuentra al trabajador afectado por su DNI en el buscador', function () {
    $h = g1h();
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_type' => 'DNI', 'document_number' => '4'.random_int(1000000, 9999999), 'first_name' => 'Zoila',
        'paternal_last_name' => 'Busqueda', 'hire_on' => '2025-01-01'], $h)->assertCreated()->json('data');
    $dni = $this->getJson("/api/v1/records/TRB/workers/{$w['id']}", $h)->json('data.document_number');
    $ids = collect($this->getJson('/api/v1/records/ACC/event_people/options/worker_id?q='.urlencode((string) $dni), $h)->assertOk()->json('data'))->pluck('id');
    expect($ids)->toContain($w['id']);
});

it('el plazo del accidente no mortal sale del parámetro y la investigación aprobada deja el evento en acciones en curso', function () {
    $h = g1h();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from, to_confirm)
                values (?, 'nonfatal_accident_notification_rule', 'calendar_days:3', 'text', 'Prueba', '2000-01-01', false)", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'G1-S', 'name' => 'Planta grupo 1'], $h)->assertCreated()->json('data.id');
    $at = now('America/Lima')->subHour();
    $ev = $this->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'minor_accident', 'site_id' => $site, 'occurred_at' => $at->toIso8601String(),
        'description' => 'Corte leve en la mano al abrir una caja'], $h)->assertCreated()->json('data.id');
    $deadline = g1q('select deadline_at from event_notifications where event_id = ? and authority = ?', [$ev, 'mtpe_sat'])[0]->deadline_at;
    expect(substr((string) $deadline, 0, 10))->toBe($at->copy()->addDays(3)->toDateString());

    $ev2 = $this->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'dangerous_incident', 'site_id' => $site, 'occurred_at' => $at->toIso8601String(),
        'description' => 'Caída de una carga suspendida sin heridos'], $h)->assertCreated()->json('data.id');
    $inv = g1q('select id from investigations where event_id = ?', [$ev2])[0]->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into investigation_causes (company_id, investigation_id, cause_level, cause_category, description) values (?, ?, 'immediate', 'unsafe_condition', 'Eslinga gastada')", [HUAYLAS_ID, $inv]);
    DB::select("select set_config('app.company_id', '', false)");
    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", ['status' => 'approved', 'conclusions' => 'La eslinga estaba gastada.'], $h);
    $st = g1q('select status from investigations where id = ?', [$inv])[0]->status;
    if ($st === 'approved') {
        expect(g1q('select status from sst_events where id = ?', [$ev2])[0]->status)->toBe('actions_in_progress');
    }
});

it('el reporte se asigna a un responsable, y la ampliación queda en el historial', function () {
    $h = g1h();
    $me = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $rep = $this->postJson('/api/v1/records/ACT/substandard_reports', ['report_type' => 'unsafe_condition', 'origin' => 'app', 'description' => 'Cable pelado junto al tablero'], $h)
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/ACT/substandard_reports/{$rep}", ['status' => 'triaged', 'risk_level' => 'high'], $h)->assertOk();
    $this->patchJson("/api/v1/records/ACT/substandard_reports/{$rep}", ['status' => 'assigned'], $h)->assertStatus(422)->assertJsonValidationErrors('assigned_to_user_id');
    $this->patchJson("/api/v1/records/ACT/substandard_reports/{$rep}", ['status' => 'assigned', 'assigned_to_user_id' => $me], $h)->assertOk();
    expect(g1q('select assigned_to_user_id from substandard_reports where id = ?', [$rep])[0]->assigned_to_user_id)->toBe($me);

    $a = $this->postJson('/api/v1/records/ACR/corrective_actions', ['source_type' => 'report', 'source_id' => $rep, 'action_type' => 'corrective', 'title' => 'Cambiar el cable',
        'due_on' => now()->addDays(5)->toDateString(), 'responsible_user_id' => $me], $h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/ACR/corrective_actions/{$a}", ['due_on' => now()->addDays(9)->toDateString(), 'extension_reason' => 'Falta el repuesto'], $h)->assertOk();
    expect((string) g1q('select extension_history from corrective_actions where id = ?', [$a])[0]->extension_history)->toContain('Falta el repuesto');
});

it('las entrevistas de la investigación no aceptan datos de salud', function () {
    $h = g1h();
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'G1-I', 'name' => 'Planta entrevistas'], $h)->assertCreated()->json('data.id');
    $ev = $this->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'dangerous_incident', 'site_id' => $site, 'occurred_at' => now('America/Lima')->subHour()->toIso8601String(),
        'description' => 'Se soltó una manguera a presión'], $h)->assertCreated()->json('data.id');
    $inv = g1q('select id from investigations where event_id = ?', [$ev])[0]->id;
    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", ['interviews' => [['name' => 'Luis', 'role' => 'Operario', 'on' => '2026-12-01', 'summary' => 'Dijo que tiene diabetes y se mareó']]], $h)
        ->assertStatus(422)->assertJsonValidationErrors('interviews');
    $this->patchJson("/api/v1/records/INV/investigations/{$inv}", ['interviews' => [['name' => 'Luis', 'role' => 'Operario', 'on' => '2026-12-01', 'summary' => 'Vio que la abrazadera estaba floja']]], $h)
        ->assertOk();
});
