<?php

use App\Modules\TRB\WorkerRequirements;
use Illuminate\Support\Facades\DB;

// Los asistentes de la app (docs/07 §3.3) usan los endpoints existentes con estas secuencias y datos.
// Línea base, registrar evento, solicitar PETAR y expediente SUNAFIL.

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('asistente de línea base: crea, carga preguntas, responde y aprueba con brechas', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $a = $this->postJson('/api/v1/records/LBA/baseline_assessments', ['title' => 'Línea base asistente', 'assessment_on' => date('Y-m-d'), 'site_id' => null, 'is_initial' => true], $h)
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/lba/assessments/{$a}/load", [], $h)->assertOk();
    $items = $this->getJson("/api/v1/records/LBA/baseline_items?f[assessment_id]={$a}&per_page=100", $h)->json('data');
    expect($items)->not->toBeEmpty();
    foreach ($items as $k => $i) {
        $this->patchJson("/api/v1/records/LBA/baseline_items/{$i['id']}", ['result' => $k === 0 ? 'non_compliant' : 'compliant', 'evidence_notes' => null], $h)->assertOk();
    }
    $this->patchJson("/api/v1/records/LBA/baseline_assessments/{$a}", ['status' => 'in_review'], $h)->assertOk();
    $this->patchJson("/api/v1/records/LBA/baseline_assessments/{$a}", ['status' => 'approved'] + SOLE, $h)->assertOk();
    expect($this->getJson("/api/v1/records/LBA/baseline_gaps?f[assessment_id]={$a}", $h)->json('meta.total'))->toBe(1);
});

it('asistente de evento: evento, afectado, testigo y notificación con constancia', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'WZ-ACC', 'name' => 'Sede asistente'], $h)->json('data.id');
    $w1 = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '70001111', 'first_name' => 'Ana', 'paternal_last_name' => 'Afectada'], $h)->json('data.id');
    $w2 = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '70002222', 'first_name' => 'Tito', 'paternal_last_name' => 'Testigo'], $h)->json('data.id');
    $ev = $this->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'minor_accident', 'occurred_at' => now()->subHours(2)->toIso8601String(), 'site_id' => $site,
        'exact_location' => 'Línea 3', 'description' => 'Corte en la mano al retirar una pieza', 'activity_at_time' => null, 'immediate_actions' => 'Se detuvo la máquina',
        'origin' => 'web', 'witnesses' => ['Tito Testigo']], $h)->assertCreated();
    $id = $ev->json('data.id');
    expect($ev->json('data.code'))->toStartWith('ACC-');
    $this->postJson('/api/v1/records/ACC/event_people', ['event_id' => $id, 'person_role' => 'injured', 'worker_id' => $w1, 'external_person_name' => 'Ana Afectada',
        'injury_type' => 'Corte', 'body_part' => 'Mano izquierda', 'injury_agent' => 'Disco de amoladora', 'lost_days' => 2, 'medical_attention_place' => 'Tópico de la sede'], $h)->assertCreated();
    $this->postJson('/api/v1/records/ACC/event_people', ['event_id' => $id, 'person_role' => 'witness', 'worker_id' => $w2, 'external_person_name' => 'Tito Testigo'], $h)->assertCreated();
    $n = $this->getJson("/api/v1/records/ACC/event_notifications?f[event_id]={$id}&f[authority]=mtpe_sat", $h)->json('data.0');
    expect($n['status'])->toBe('pending');
    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n['id']}", ['status' => 'sent', 'channel' => 'sat_online', 'notification_number' => 'SAT-123',
        'notified_at' => now()->toIso8601String()], $h)->assertOk();
    $e = $this->getJson("/api/v1/records/ACC/sst_events/{$id}", $h)->json('data');
    expect($e['status'])->toBe('notified')->and((int) $e['lost_days'])->toBe(2)->and((int) $e['injured_count'])->toBe(1);
});

it('asistente de PETAR: permiso con cuadrilla y verificaciones enviado a aprobación', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'WZ-PTR', 'name' => 'Sede PETAR'], $h)->json('data.id');
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '70003333', 'first_name' => 'Eli', 'paternal_last_name' => 'Altura'], $h)->json('data.id');
    // Los tipos con su lista y cadena se configuran fuera del motor común (checklist y approval_chain son de solo lectura allí).
    $type = DB::selectOne(
        "insert into permit_types (company_id, code, name, category, validity_hours, requires_fitness, requires_sctr, requires_ats, checklist, approval_chain)
         values (?, 'WZ-ALT', 'Altura asistente', 'work_at_height', 8, false, false, false, ?::jsonb, ?::jsonb) returning id",
        [HUAYLAS_ID, json_encode([['code' => 'C1', 'question' => '¿Arnés inspeccionado?', 'phase' => 'pre_start']]), json_encode([['step' => 1, 'role' => 'sst_supervisor']])]
    )->id;
    $p = $this->postJson('/api/v1/records/PTR/work_permits', ['permit_type_id' => $type, 'site_id' => $site, 'location_text' => 'Techo', 'work_description' => 'Cambio de luminarias',
        'executor_leader_worker_id' => $w, 'crew' => [['worker_id' => $w, 'name' => 'Eli Altura', 'role' => 'leader']], 'valid_from' => now()->addHour()->toIso8601String()], $h)
        ->assertCreated();
    $id = $p->json('data.id');
    $this->postJson('/api/v1/records/PTR/permit_checks', ['work_permit_id' => $id, 'check_phase' => 'pre_start', 'item_code' => 'C1', 'question' => '¿Arnés inspeccionado?', 'answer' => 'yes', 'comment' => null], $h)
        ->assertCreated();
    // RN-PTR-01 se prueba en PEN/Grupo2CampoTest: aquí el ejecutante cumple sus requisitos al enviar.
    app()->instance(WorkerRequirements::class, new class extends WorkerRequirements
    {
        public function __construct() {}

        public function evaluate(array $ids): array
        {
            return [];
        }
    });
    $this->patchJson("/api/v1/records/PTR/work_permits/{$id}", ['status' => 'pending_approval'], $h)->assertOk()->assertJsonPath('data.status', 'pending_approval');
    expect($this->getJson("/api/v1/records/PTR/permit_approvals?f[work_permit_id]={$id}", $h)->json('meta.total'))->toBe(1);
});

it('asistente de expediente SUNAFIL: crea con orden, inspector y obligaciones y lo arma', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $d = $this->postJson('/api/v1/records/SUN/inspection_dossiers', ['title' => 'Inspección SUNAFIL · Orden 123-2026', 'request_type' => 'sunafil_inspection',
        'inspection_order_number' => '123-2026', 'inspector_name' => 'Inspectora Prueba', 'appearance_at' => now()->addDays(3)->toIso8601String(),
        'period_from' => date('Y').'-01-01', 'period_to' => date('Y-m-d'), 'site_id' => null, 'scope_modules' => ['CAP', 'EMO'],
        'scope' => ['obligations' => ['CAP', 'EMO'], 'worker_id' => null]], $h)->assertCreated()->json('data.id');
    $b = sunBuild($d, ['worker_id' => null], $h);
    expect($b->json('data.total'))->toBeGreaterThan(0);
    expect($this->getJson("/api/v1/records/SUN/inspection_dossiers/{$d}", $h)->json('data.inspection_order_number'))->toBe('123-2026');
});

it('un nuevo diagnóstico de línea base trae como sugerencia las respuestas del anterior aprobado (LBA §7)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $old = DB::selectOne("insert into baseline_assessments (company_id, title, assessment_on, status, approved_at) values (?, 'Línea base 2030', '2030-06-01', 'approved', now()) returning id", [HUAYLAS_ID])->id;
    DB::insert("insert into baseline_items (company_id, assessment_id, lineament_code, lineament_name, item_code, question, result, evidence_notes, sort_order)
        values (?, ?, 'L99', 'Propios', 'EMP-01', '¿Se revisa el plan de emergencia cada año?', 'partial', 'Solo en la sede principal', 1)", [HUAYLAS_ID, $old]);
    DB::select("select set_config('app.company_id', '', false)");

    $new = $this->postJson('/api/v1/records/LBA/baseline_assessments', ['title' => 'Línea base 2031', 'assessment_on' => '2031-06-01'], $h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update baseline_assessments set previous_assessment_id = ? where id = ?', [$old, $new]);
    DB::select("select set_config('app.company_id', '', false)");
    $r = $this->postJson("/api/v1/lba/assessments/{$new}/load", [], $h)->assertOk()->json('data');
    expect($r['previous_assessment_id'])->toBe($old)->and($r['suggested'])->toBeGreaterThanOrEqual(1);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $item = DB::selectOne("select result, evidence_notes from baseline_items where assessment_id = ? and item_code = 'EMP-01' and deleted_at is null", [$new]);
    expect($item->result)->toBe('pending')->and($item->evidence_notes)->toContain('Parcial')->toContain('Solo en la sede principal');
});
