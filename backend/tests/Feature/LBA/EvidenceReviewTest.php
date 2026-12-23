<?php

// Evidencias del diagnóstico: el archivo lo da por conforme una persona. Sin eso no se aprueba, y cambiar el archivo lo vuelve
// a dejar por revisar.

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

function evFile(array $h): string
{
    return test()->post('/api/v1/files', ['file' => UploadedFile::fake()->image('evidencia.jpg'), 'module' => 'LBA'], $h)->assertCreated()->json('data.id');
}

it('no aprueba el diagnóstico hasta que alguien da conforme cada evidencia', function () {
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $a = $this->postJson('/api/v1/records/LBA/baseline_assessments', ['title' => 'Con evidencias'], $h)->assertCreated()->json('data.id');
    $i = $this->postJson('/api/v1/records/LBA/baseline_items', ['assessment_id' => $a, 'lineament_code' => 'L1', 'item_code' => '1.1', 'question' => '¿Hay política?',
        'result' => 'compliant', 'evidence_file_id' => evFile($h)], $h)->assertCreated()->assertJsonPath('data.evidence_status', 'pending')->json('data.id');
    $url = "/api/v1/records/LBA/baseline_assessments/{$a}";
    $this->patchJson($url, ['status' => 'in_review'], $h)->assertOk();
    $this->patchJson($url, ['status' => 'approved'], $h)->assertStatus(422)
        ->assertJsonPath('errors.status.0', 'Falta 1 evidencia por dar conforme. Ábrela en «Revisar evidencias» y confirma que es el archivo correcto.');

    // Observar exige decir qué corregir; el estado no se puede escribir desde el formulario.
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'observed'], $h)->assertStatus(422);
    $this->patchJson("/api/v1/records/LBA/baseline_items/{$i}", ['evidence_status' => 'accepted'], $h);
    expect(DB::selectOne('select evidence_status as s from baseline_items where id = ?', [$i])->s)->toBe('pending');
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'observed', 'notes' => 'No es la política vigente.'], $h)->assertOk();
    $this->patchJson($url, ['status' => 'approved'], $h)->assertStatus(422);

    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'] + SOLE, $h)->assertOk();
    $this->getJson("/api/v1/lba/assessments/{$a}/evidence", $h)->assertOk()->assertJsonPath('data.0.status', 'accepted')->assertJsonPath('data.0.self_reviewed', true);

    // Cambiar el archivo la deja otra vez por revisar.
    $this->patchJson("/api/v1/records/LBA/baseline_items/{$i}", ['evidence_file_id' => evFile($h)], $h)->assertOk()->assertJsonPath('data.evidence_status', 'pending');
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'] + SOLE, $h)->assertOk();
    $this->patchJson($url, ['status' => 'approved'] + SOLE, $h)->assertOk();
    $this->postJson("/api/v1/lba/items/{$i}/evidence-review", ['decision' => 'accepted'], $h)->assertStatus(409);
    expect(DB::selectOne("select count(*) as n from audit_logs where entity_id = ? and action in ('approve', 'return')", [$i])->n)->toBeGreaterThanOrEqual(3);
});
