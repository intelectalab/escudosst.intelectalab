<?php

// docs/08 §9 y §18: datos médicos bajo /api/v1/medical/... (EMO, VMD, DES, VUL y AUD), con clave médica (401 reauth_required
// sin X-Reauth-Token), Cache-Control: no-store y compatibilidad con las rutas anteriores (/emo, /vmd, /des, /vul).

use App\Core\Auth\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake('local');
    DB::connection('medical')->beginTransaction();
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $uid = DB::selectOne('select id from users where email = ?', [ESENCIAL_EMAIL])->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $role = DB::selectOne("select id from roles where account_id is null and code = 'occupational_doctor'")->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now())", [HUAYLAS_ID, $uid, $role]);
    foreach (['EMO', 'VMD', 'DES', 'VUL', 'AUD'] as $mod) {
        DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = ? and deleted_at is null", [HUAYLAS_ID, $mod]);
    }
    DB::select("select set_config('app.company_id', '', false)");
});

afterEach(function () {
    DB::connection('medical')->rollBack();
    app('auth')->forgetGuards();
    Permissions::flush();
});

function medAs(string $email): array
{
    app('auth')->forgetGuards();
    Permissions::flush();

    return authHeaders(tokenFor($email), HUAYLAS_ID);
}

function medInHuaylas(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

it('exige clave médica (401 reauth_required) y Cache-Control: no-store en todas las rutas /medical/...', function () {
    $doc = medAs(ESENCIAL_EMAIL);
    foreach ([
        '/api/v1/medical/medical-exams',
        '/api/v1/medical/surveillance-programs',
        '/api/v1/medical/surveillance-cases',
        '/api/v1/medical/clinical-notes',
        '/api/v1/medical/medical-leave-details',
        '/api/v1/medical/vulnerability-records',
    ] as $path) {
        $res = $this->getJson($path, $doc)->assertStatus(401)->assertJsonPath('type', 'reauth_required');
        expect((string) $res->headers->get('Cache-Control'))->toContain('no-store');
    }

    // Un rol no médico (Jefe SST) recibe 403 en las rutas clínicas bajo /medical/...
    $sst = medAs(CORPORATIVO_EMAIL);
    foreach ([
        '/api/v1/medical/medical-exams',
        '/api/v1/medical/surveillance-cases',
        '/api/v1/medical/medical-leave-details',
        '/api/v1/medical/vulnerability-records',
    ] as $path) {
        $this->getJson($path, $sst)->assertStatus(403);
    }
});

it('opera EMO clínico, aptitud y archivos bajo /medical/... manteniendo los alias /emo/...', function () {
    $sst = medAs(CORPORATIVO_EMAIL);
    $worker = $this->postJson('/api/v1/records/TRB/workers', [
        'document_number' => (string) random_int(61000000, 61999999),
        'first_name' => 'Lucía',
        'paternal_last_name' => 'Contrato',
    ], $sst)->assertCreated()->json('data.id');

    $order = medInHuaylas(fn () => DB::selectOne(
        "insert into medical_exam_orders (company_id, worker_id, exam_type, clinic_name, scheduled_at, status) values (?, ?, 'periodic', 'Clínica Sur', now(), 'attended') returning id",
        [HUAYLAS_ID, $worker]
    )->id);

    $doc = medAs(ESENCIAL_EMAIL);
    $token = medReauth('/api/v1/auth/reauth', $doc, ESENCIAL_EMAIL)->assertOk()->json('data.reauth_token');
    $m = $doc + ['X-Reauth-Token' => $token];

    // Registrar resultado clínico en /medical/orders/{order}/clinical (sin emitir aptitud aún).
    $examId = $this->putJson("/api/v1/medical/orders/{$order}/clinical", [
        'exam_on' => now()->toDateString(),
        'fitness_result' => 'pending',
        'observations' => 'Audiometría en revisión',
        'diagnoses' => [['code' => 'H83.3', 'description' => 'Trauma acústico']],
    ], $m)->assertCreated()->json('data.id');

    // Listar y consultar el examen por su propio ID bajo /medical/medical-exams.
    $list = $this->getJson("/api/v1/medical/medical-exams?worker_id={$worker}", $m)->assertOk();
    expect((string) $list->headers->get('Cache-Control'))->toContain('no-store')
        ->and(collect($list->json('data'))->pluck('id'))->toContain($examId);

    $show = $this->getJson("/api/v1/medical/medical-exams/{$examId}", $m)->assertOk();
    expect($show->json('data.id'))->toBe($examId)
        ->and($show->json('data.worker_id'))->toBe($worker)
        ->and($show->json('data.diagnoses.0.code'))->toBe('H83.3');

    // Emitir la aptitud desde POST /medical/medical-exams/{id}/fitness (docs/08 §9).
    $fit = $this->postJson("/api/v1/medical/medical-exams/{$examId}/fitness", [
        'fitness_result' => 'fit_with_restrictions',
        'work_restrictions' => 'Usar protección auditiva doble en zona de máquinas',
        'fitness_valid_until' => now()->addYear()->toDateString(),
    ], $m)->assertOk();
    expect($fit->json('data.fitness_result'))->toBe('fit_with_restrictions');

    $published = medInHuaylas(fn () => DB::selectOne('select status, work_restrictions from fitness_status where worker_id = ? and is_current', [$worker]));
    expect($published->status)->toBe('fit_with_restrictions')
        ->and($published->work_restrictions)->toBe('Usar protección auditiva doble en zona de máquinas');

    // Adjuntar y descargar archivo bajo /medical/medical-exams/{id}/files y /medical/medical-exam-files/{id}/download.
    $pdf = UploadedFile::fake()->createWithContent('audiometria.pdf', samplePdfForTests());
    $fileId = $this->post("/api/v1/medical/medical-exams/{$examId}/files", ['file_kind' => 'audiometry', 'file' => $pdf], $m)
        ->assertCreated()->json('data.id');
    $dl = $this->get("/api/v1/medical/medical-exam-files/{$fileId}/download", $m)->assertOk();
    expect((string) $dl->headers->get('Cache-Control'))->toContain('no-store');

    // Historia ocupacional y alias anterior /emo/orders/{order}/clinical siguen respondiendo igual.
    $this->getJson("/api/v1/medical/workers/{$worker}/history", $m)->assertOk()->assertJsonPath('data.exams.0.id', $examId);
    $this->getJson("/api/v1/emo/orders/{$order}/clinical", $m)->assertOk()->assertJsonPath('data.exam.id', $examId);
});

it('opera vigilancia médica, notas clínicas, descansos médicos, vulnerabilidad y bitácora médica bajo /medical/...', function () {
    $sst = medAs(CORPORATIVO_EMAIL);
    $worker = $this->postJson('/api/v1/records/TRB/workers', [
        'document_number' => (string) random_int(62000000, 62999999),
        'first_name' => 'Mateo',
        'paternal_last_name' => 'Vigilancia',
    ], $sst)->assertCreated()->json('data.id');

    $absence = medInHuaylas(fn () => DB::selectOne(
        "insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status) values (?, ?, 'medical_leave', current_date - 2, current_date, 'registered') returning id",
        [HUAYLAS_ID, $worker]
    )->id);

    $doc = medAs(ESENCIAL_EMAIL);
    $token = medReauth('/api/v1/auth/reauth', $doc, ESENCIAL_EMAIL)->assertOk()->json('data.reauth_token');
    $m = $doc + ['X-Reauth-Token' => $token];

    // VMD: programas, casos y notas clínicas bajo /medical/...
    $progId = $this->postJson('/api/v1/medical/surveillance-programs', [
        'code' => 'VMD-MED-1',
        'name' => 'Conservación auditiva',
        'target_risk' => 'noise',
    ], $m)->assertCreated()->json('data.id');
    $this->getJson('/api/v1/medical/surveillance-programs', $m)->assertOk();

    $caseId = $this->postJson('/api/v1/medical/surveillance-cases', [
        'program_id' => $progId,
        'worker_id' => $worker,
        'risk_classification' => 'medium',
        'reason' => 'Control periódico por ruido',
    ], $m)->assertCreated()->json('data.id');
    $this->getJson("/api/v1/medical/surveillance-cases/{$caseId}", $m)->assertOk()->assertJsonPath('data.case.id', $caseId);

    $noteId = $this->postJson("/api/v1/medical/surveillance-cases/{$caseId}/clinical-notes", [
        'note_type' => 'follow_up',
        'subjective' => 'Refiere buena tolerancia a protectores.',
        'plan' => 'Control en 6 meses.',
    ], $m)->assertCreated()->json('data.id');
    $this->getJson("/api/v1/medical/surveillance-cases/{$caseId}/clinical-notes", $m)->assertOk()->assertJsonPath('data.0.id', $noteId);
    $this->getJson("/api/v1/medical/clinical-notes?surveillance_case_id={$caseId}", $m)->assertOk()->assertJsonPath('data.0.id', $noteId);

    // DES: detalle médico del descanso bajo /medical/absences/{id}/medical y /medical/medical-leave-details/{id}
    $detailId = $this->putJson("/api/v1/medical/absences/{$absence}/medical", [
        'diagnosis_code' => 'S61.4',
        'diagnosis_description' => 'Herida leve',
        'issuing_entity' => 'essalud',
    ], $m)->assertCreated()->json('data.id');
    $this->getJson("/api/v1/medical/medical-leave-details?worker_id={$worker}", $m)->assertOk()->assertJsonPath('data.0.id', $detailId);
    $this->getJson("/api/v1/medical/medical-leave-details/{$detailId}", $m)->assertOk()->assertJsonPath('data.diagnosis_code', 'S61.4');
    $this->putJson("/api/v1/medical/medical-leave-details/{$detailId}", [
        'diagnosis_code' => 'S61.5',
        'diagnosis_description' => 'Actualizado',
        'issuing_entity' => 'essalud',
    ], $m)->assertOk();
    $cert = UploadedFile::fake()->createWithContent('citt.pdf', samplePdfForTests());
    $this->post("/api/v1/medical/medical-leave-details/{$detailId}/certificate", ['file' => $cert], $m)->assertCreated();
    $certDl = $this->get("/api/v1/medical/medical-leave-details/{$detailId}/certificate", $m)->assertOk();
    expect((string) $certDl->headers->get('Cache-Control'))->toContain('no-store');
    $this->getJson("/api/v1/des/absences/{$absence}/medical", $m)->assertOk()->assertJsonPath('data.detail.diagnosis_code', 'S61.5');

    // VUL: condiciones de vulnerabilidad bajo /medical/vulnerability-records y alias /vul/records
    $vulId = $this->postJson('/api/v1/medical/vulnerability-records', [
        'worker_id' => $worker,
        'vulnerability_type' => 'chronic_condition',
        'starts_on' => now()->toDateString(),
        'details' => 'Seguimiento preventivo',
    ], $m)->assertCreated()->json('data.id');
    $this->getJson('/api/v1/medical/vulnerability-records', $m)->assertOk();
    $this->getJson("/api/v1/medical/vulnerability-records/{$vulId}", $m)->assertOk()->assertJsonPath('data.id', $vulId);
    $this->patchJson("/api/v1/medical/vulnerability-records/{$vulId}", [
        'vulnerability_type' => 'chronic_condition',
        'starts_on' => now()->toDateString(),
        'ends_on' => now()->toDateString(),
    ], $m)->assertOk()->assertJsonPath('data.status', 'ended');
    $this->getJson('/api/v1/vul/records', $m)->assertOk();

    // AUD: bitácora de accesos de la propia base médica en /medical/access-log (con Cache-Control: no-store)
    $log = $this->getJson("/api/v1/medical/access-log?worker_id={$worker}", $doc)->assertOk();
    expect((string) $log->headers->get('Cache-Control'))->toContain('no-store')
        ->and($log->json('meta.total'))->toBeGreaterThanOrEqual(4);
});
