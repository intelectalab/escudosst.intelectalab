<?php

// Un registro que sigue un proceso no nace terminado, y los votos del comité no se escriben desde un formulario.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
});

it('no deja crear un registro ya cerrado, aprobado o vigente', function (string $path, array $body, string $status) {
    $this->postJson("/api/v1/records/{$path}", $body + ['status' => $status], $this->h)->assertStatus(422)->assertJsonValidationErrors('status');
})->with([
    'diagnóstico aprobado' => ['LBA/baseline_assessments', ['title' => 'Directo'], 'approved'],
    'comité activo' => ['COM/committees', ['committee_type' => 'committee', 'name' => 'Directo', 'period_start_on' => '2026-01-01', 'period_end_on' => '2027-12-31', 'members_required' => 4], 'active'],
    'capacitación completada' => ['CAP/trainings', ['title' => 'Directa', 'training_type' => 'induction'], 'completed'],
]);

it('el formulario recibe con qué estados puede empezar cada registro', function () {
    $res = collect($this->getJson('/api/v1/records/COM', $this->h)->assertOk()->json('resources'));
    $status = collect($res->firstWhere('table', 'committees')['fields'])->firstWhere('name', 'status');
    expect($status['start'])->toBe(['forming']);
});

it('la elección, sus candidatos y sus votos solo se mueven desde el proceso electoral', function () {
    $res = collect($this->getJson('/api/v1/records/COM', $this->h)->assertOk()->json('resources'));
    foreach (['elections', 'election_candidates'] as $t) {
        $r = $res->firstWhere('table', $t);
        if ($r) {
            expect($r['can']['create'])->toBeFalse()->and($r['can']['update'])->toBeFalse()->and($r['can']['delete'])->toBeFalse();
        }
    }
    $code = $this->postJson('/api/v1/records/COM/elections', ['title' => 'Directa', 'votes_cast' => 99], $this->h)->status();
    expect($code)->toBeIn([403, 409])
        ->and((int) DB::selectOne("select count(*) as n from elections where title = 'Directa'")->n)->toBe(0);
});

it('«Aprobado» sale de la nota y la nota mínima de la capacitación', function () {
    $t = $this->postJson('/api/v1/records/CAP/trainings', ['title' => 'Con nota mínima', 'training_type' => 'induction', 'passing_score' => 14], $this->h)->assertCreated()->json('data.id');
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '60606077', 'first_name' => 'Nota', 'paternal_last_name' => 'Baja'], $this->h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/CAP/training_evaluations', ['training_id' => $t, 'worker_id' => $w, 'evaluation_type' => 'post', 'score' => 10, 'max_score' => 20, 'passed' => true], $this->h)
        ->assertCreated()->assertJsonPath('data.passed', false);
});
