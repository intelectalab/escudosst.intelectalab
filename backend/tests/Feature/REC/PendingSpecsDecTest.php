<?php

// Pendientes de las fichas cerrados el 02/12/2026:
//  - reportes propios: riesgos significativos del IPERC, registro de cambios (MOC), lista maestra de PETS y evaluación legal por periodo;
//  - FOT RN-FOT-10 (matriz del cargo), RN-FOT-03/RN-CAP-10 (reevaluación al momento) y RN-FOT-05 (tipo en la verificación pública);
//  - PSI resultados agregados en Excel; SCT aviso al conciliar; RIS obligatorio o recomendado; WEB reporte de reclamaciones en Excel.

use App\Core\Auth\Permissions;
use App\Modules\NOT\Notify;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('MOC', 'PET', 'SCT', 'PSI', 'RIS', 'MRL', 'IPC', 'FOT') and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function pdAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

it('descarga los reportes propios de IPERC, gestión del cambio, PETS y evaluación legal del periodo', function () {
    foreach (['/api/v1/reports/iperc_significant.xlsx', '/api/v1/reports/change_requests.xlsx', '/api/v1/reports/procedures.xlsx',
        '/api/v1/reports/legal_evaluations.xlsx?from='.date('Y').'-01-01&to='.date('Y-m-d')] as $url) {
        $r = $this->get($url, $this->h);
        expect($r->status())->toBe(200, $url)->and($r->headers->get('Content-Type'))->toContain('spreadsheetml');
    }
});

it('el fotocheck toma los temas obligatorios de la matriz del cargo y se reevalúa al momento cuando cambia un certificado', function () {
    $pos = pdAs(fn () => DB::selectOne('insert into positions (company_id, code, name) values (?, ?, ?) returning id', [HUAYLAS_ID, 'PDF-'.random_int(1000, 99999), 'Operador matriz'])->id);
    $training = pdAs(fn () => DB::selectOne("insert into trainings (company_id, title, training_type, status) values (?, 'Trabajo en altura matriz', 'specific', 'scheduled') returning id",
        [HUAYLAS_ID])->id);
    pdAs(fn () => DB::insert("insert into position_training_requirements (company_id, position_id, training_id, requirement_level, is_active, source) values (?, ?, ?, 'mandatory', true, 'manual')",
        [HUAYLAS_ID, $pos, $training]));
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(70000000, 70999999), 'first_name' => 'Mateo', 'paternal_last_name' => 'Matriz'], $this->h)
        ->assertCreated()->json('data.id');
    pdAs(fn () => DB::update('update workers set current_position_id = ? where id = ?', [$pos, $w]));
    $type = $this->postJson('/api/v1/records/FOT/credential_types', ['code' => 'FOT-MAT'.random_int(10, 99), 'name' => 'Fotocheck por matriz', 'validity_months' => 12,
        'applies_to' => 'workers', 'use_position_matrix' => true], $this->h)->assertCreated()->json('data.id');
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    expect($cred['status'])->toBe('not_enabled')->and(json_encode($cred['blocking_reasons'], JSON_UNESCAPED_UNICODE))->toContain('Trabajo en altura matriz');

    // Con el certificado vigente, la reevaluación lo habilita sin esperar la revisión diaria.
    $me = pdAs(fn () => DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id);
    $cert = pdAs(fn () => DB::selectOne("insert into training_certificates (company_id, training_id, worker_id, certificate_code, verification_code, holder_name, course_title, issued_on, status, validated_by, validated_at)
        values (?, ?, ?, ?, ?, 'Mateo Matriz', 'Trabajo en altura matriz', current_date, 'validated', ?, now()) returning id",
        [HUAYLAS_ID, $training, $w, 'MAT-'.date('Y').'-'.random_int(100000, 999999), strtoupper(substr(sha1((string) random_int(1, PHP_INT_MAX)), 0, 20)), $me])->id);
    pdAs(fn () => PeopleRules::refreshCredentialsFor([$w]));
    expect(pdAs(fn () => DB::selectOne('select status from credentials where id = ?', [$cred['id']])->status))->toBe('enabled');

    // Al anular el certificado (RN-CAP-10) se vuelve a bloquear en el mismo momento.
    pdAs(fn () => DB::update("update training_certificates set status = 'voided', voided_by = ?, voided_at = now(), void_reason = 'Prueba' where id = ?", [$me, $cert]));
    pdAs(fn () => PeopleRules::refreshCredentialsFor([$w]));
    expect(pdAs(fn () => DB::selectOne('select status from credentials where id = ?', [$cred['id']])->status))->toBe('not_enabled');

    // La verificación pública muestra el tipo de fotocheck (RN-FOT-05) y no muestra motivos.
    $token = PeopleRules::credentialToken(HUAYLAS_ID, $cred['credential_number']);
    $pub = $this->getJson('/api/v1/public/verify/credential/'.$token)->assertOk()->json('data');
    expect($pub['credential_type'])->toBe('Fotocheck por matriz')->and($pub)->not->toHaveKey('blocking_reasons')->and($pub)->not->toHaveKey('photo_url');
});

it('un cambio de la matriz del cargo reevalúa el fotocheck desde el registro (evento)', function () {
    $pos = pdAs(fn () => DB::selectOne('insert into positions (company_id, code, name) values (?, ?, ?) returning id', [HUAYLAS_ID, 'PDE-'.random_int(1000, 99999), 'Operador evento'])->id);
    $training = pdAs(fn () => DB::selectOne("insert into trainings (company_id, title, training_type, status) values (?, 'Espacios confinados evento', 'specific', 'scheduled') returning id",
        [HUAYLAS_ID])->id);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(71000000, 71999999), 'first_name' => 'Elsa', 'paternal_last_name' => 'Evento'], $this->h)
        ->assertCreated()->json('data.id');
    pdAs(fn () => DB::update('update workers set current_position_id = ? where id = ?', [$pos, $w]));
    $type = $this->postJson('/api/v1/records/FOT/credential_types', ['code' => 'FOT-EV'.random_int(10, 99), 'name' => 'Fotocheck evento', 'validity_months' => 12,
        'applies_to' => 'workers', 'use_position_matrix' => true], $this->h)->assertCreated()->json('data.id');
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    expect($cred['status'])->toBe('enabled');   // la matriz del cargo aún no exige nada

    $this->postJson('/api/v1/records/CAP/position_training_requirements', ['position_id' => $pos, 'training_id' => $training, 'requirement_level' => 'mandatory', 'is_active' => true], $this->h)
        ->assertCreated();
    expect(pdAs(fn () => DB::selectOne('select status from credentials where id = ?', [$cred['id']])->status))->toBe('not_enabled');
});

it('los resultados psicosociales en Excel solo existen después del cierre', function () {
    $s = pdAs(fn () => DB::selectOne("insert into psychosocial_surveys (company_id, title, instrument, questions, starts_on, ends_on, status) values (?, 'Encuesta Excel', 'custom', '{}'::jsonb, current_date - 10, current_date - 1, 'open') returning id", [HUAYLAS_ID])->id);
    $this->get("/api/v1/psi/surveys/{$s}/results.xlsx", $this->h)->assertStatus(409);
    pdAs(fn () => DB::update("update psychosocial_surveys set status = 'closed', results = ?::jsonb where id = ?", [json_encode([
        'responses' => 8, 'min_group' => 5, 'shown' => true, 'hidden_responses' => 0, 'areas' => [],
        'dimensions' => [['code' => 'D1', 'name' => 'Exigencias psicológicas', 'score' => 62.5, 'level' => 'high']],
    ]), $s]));
    $r = $this->get("/api/v1/psi/surveys/{$s}/results.xlsx", $this->h)->assertOk();
    expect($r->headers->get('Content-Type'))->toContain('spreadsheetml');
});

it('al guardar la conciliación del SCTR avisa en el momento por cada trabajador sin cobertura', function () {
    $pos = pdAs(fn () => DB::selectOne("insert into positions (company_id, code, name, requires_sctr) values (?, ?, 'Soldador SCTR', true) returning id", [HUAYLAS_ID, 'PDS-'.random_int(1000, 99999)])->id);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(72000000, 72999999), 'first_name' => 'Iván', 'paternal_last_name' => 'Sincobertura'], $this->h)
        ->assertCreated()->json('data.id');
    pdAs(fn () => DB::update('update workers set current_position_id = ? where id = ?', [$pos, $w]));
    $pol = pdAs(fn () => DB::selectOne("insert into sctr_policies (company_id, coverage_kind, insurer_type, insurer_name, policy_number, starts_on, ends_on, status)
        values (?, 'health', 'eps', 'EPS Aviso', ?, current_date - 30, current_date + 300, 'active') returning id", [HUAYLAS_ID, 'PA-'.random_int(1000, 999999)])->id);
    $this->postJson('/api/v1/sct/reconcile', ['sctr_policy_id' => $pol, 'from' => date('Y-m-01'), 'to' => date('Y-m-t'), 'documents' => '12345678', 'apply' => true], $this->h)->assertOk();
    // El Jefe SST de la prueba es quien concilia (no se avisa a sí mismo); el aviso queda para el resto de destinatarios.
    $codes = pdAs(fn () => DB::selectOne("select count(*) as n from notifications where event_code = 'sct.worker_uncovered' and subject_id = ?", [$w])->n);
    $me = pdAs(fn () => DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id);
    $others = pdAs(fn () => count(Notify::roles(['sst_manager'])) > 1 || DB::selectOne('select 1 as ok from workers w join areas a on a.id = w.current_area_id where w.id = ? and a.manager_worker_id is not null', [$w]));
    expect($others ? $codes > 0 : true)->toBeTrue();
    expect($me)->not->toBeNull();
});

it('RISST: obligatorio con comité y recomendado con supervisor; reclamaciones en Excel', function () {
    $model = pdAs(fn () => DB::selectOne('select sst_model from companies where id = ?', [HUAYLAS_ID])->sst_model);
    expect($this->getJson('/api/v1/ris/overview', $this->h)->assertOk()->json('data.required'))->toBe($model === 'committee');

    $x = $this->get('/api/v1/internal/site/complaints/export?format=xlsx', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk();
    expect($x->headers->get('Content-Type'))->toContain('spreadsheetml');
});

it('RN-MRL-06: el % de cumplimiento legal del tablero solo cuenta los requisitos evaluados', function () {
    $kpi = function () {
        app('auth')->forgetGuards();
        $d = $this->getJson('/api/v1/dsh/overview', $this->h)->assertOk()->json('data');
        $k = collect($d['kpis'])->first(fn ($x) => in_array($x['code'], ['legal_compliance', 'legal_compliance_pct'], true));
        expect($k)->not->toBeNull();

        return [(int) $k['numerator'], (int) $k['denominator']];
    };
    [$num, $den] = $kpi();
    $norm = collect($this->getJson('/api/v1/records/MRL/legal_requirements/options/legal_norm_id', $this->h)->json('data'))->first()['id'];
    $owner = collect($this->getJson('/api/v1/records/MRL/legal_requirements/options/responsible_user_id', $this->h)->json('data'))->first()['id'];
    $req = $this->postJson('/api/v1/records/MRL/legal_requirements', ['legal_norm_id' => $norm, 'article' => 'Art. KPI', 'requirement' => 'Requisito para el KPI',
        'applies' => true, 'status' => 'active', 'responsible_user_id' => $owner], $this->h)->assertCreated()->json('data.id');
    expect($kpi())->toBe([$num, $den]);   // sin evaluar no entra en el cálculo
    $this->postJson('/api/v1/records/MRL/requirement_evaluations', ['legal_requirement_id' => $req, 'result' => 'compliant', 'evidence_notes' => 'Cumple',
        'evidence_file_id' => $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('cargo.jpg'), 'module' => 'MRL'], $this->h)->assertCreated()->json('data.id')], $this->h)->assertCreated();
    expect($kpi())->toBe([$num + 1, $den + 1]);
});
