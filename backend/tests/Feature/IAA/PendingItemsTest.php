<?php

// Asistente IA (M-IAA): «Sugerir con IA» por tarea del IPERC (SCR-IAA-01), lectura de informes de monitoreo y de documentos de
// contratistas (SCR-IAA-03), cursos por persona y por empresa compradora (SCR-IAA-04), tasa de aceptación por caso de uso
// (§11), sugerencias aplicables en ATS y RIS (§12) y la solicitud con datos de salud registrada como rejected_sensitive (§9).

use App\Core\Auth\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('IAA', 'IPC', 'MAG', 'CTR', 'ATS', 'RIS', 'AUL', 'SUN')", [HUAYLAS_ID]);
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function pendPdf(array $lines): string
{
    $ops = "BT /F1 11 Tf 50 780 Td 14 TL\n";
    foreach ($lines as $l) {
        $ops .= '('.strtr($l, ['(' => '[', ')' => ']']).") Tj T*\n";
    }
    $z = gzcompress($ops.'ET');

    return "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
        ."3 0 obj << /Type /Page /Parent 2 0 R /Contents 4 0 R >> endobj\n4 0 obj << /Length ".strlen($z)." /Filter /FlateDecode >>\nstream\n{$z}\nendstream\nendobj\ntrailer << /Root 1 0 R >>\n%%EOF";
}

function pendMatrix($t): array
{
    $position = $t->postJson('/api/v1/records/TEN/positions', ['code' => 'IAP-'.substr(md5(uniqid()), 0, 5), 'name' => 'Pintor de fachada', 'functions' => 'Pintar fachadas'], $t->h)
        ->assertCreated()->json('data.id');
    $criteria = collect($t->getJson('/api/v1/records/IPC/iperc_matrices/options/risk_criteria_id?q=R.M.', $t->h)->json('data'))->first()['id'];
    $matrix = $t->postJson('/api/v1/records/IPC/iperc_matrices', ['code' => 'IAP-'.substr(md5(uniqid()), 0, 5), 'title' => 'Pintura', 'risk_criteria_id' => $criteria, 'position_id' => $position], $t->h)
        ->assertCreated()->json('data.id');

    return [$position, $matrix];
}

it('SCR-IAA-01: «Sugerir con IA» de una tarea del editor IPERC propone filas para esa actividad y tarea', function () {
    [$position, $matrix] = pendMatrix($this);
    $r = $this->postJson('/api/v1/iaa/iperc/suggest', ['position_id' => $position, 'matrix_id' => $matrix, 'process' => 'Acabados',
        'activity' => 'Pintado exterior', 'task' => 'Trabajo en altura sobre andamio'], $this->h)->assertOk();
    $s = $r->json('data.suggestions');
    expect($s)->not->toBeEmpty()->and($s[0]['payload']['task'])->toBe('Trabajo en altura sobre andamio')
        ->and($s[0]['payload']['activity'])->toBe('Pintado exterior')->and($s[0]['payload']['process'])->toBe('Acabados');

    $this->postJson("/api/v1/iaa/suggestions/{$s[0]['id']}/accept", [], $this->h)->assertOk()->assertJsonPath('data.status', 'accepted');
    $rows = $this->getJson("/api/v1/ipc/matrices/{$matrix}/workspace", $this->h)->json('data.rows');
    expect($rows[0]['task'])->toBe('Trabajo en altura sobre andamio')->and($rows[0]['ai_assisted'])->toBeTrue();
});

it('§9: la solicitud con datos de salud se rechaza y queda como rejected_sensitive sin el texto ni consumir cupo', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $before = (int) DB::selectOne("select count(*) as n from ai_requests where status = 'rejected_sensitive'")->n;
    $used = $this->getJson('/api/v1/iaa/usage', $this->h)->assertOk()->json('data.used');

    $this->postJson('/api/v1/iaa/suggest', ['feature' => 'controls', 'text' => 'el operario tiene diabetes y trabaja en altura'], $this->h)->assertStatus(422);
    [$position] = pendMatrix($this);
    $this->postJson('/api/v1/iaa/iperc/suggest', ['position_id' => $position, 'task' => 'Pintar con diagnóstico de hipertensión'], $this->h)->assertStatus(422);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $rows = DB::select("select feature, module_code, input_summary, contains_medical_data from ai_requests where status = 'rejected_sensitive' order by created_at desc limit 2");
    expect($rows)->toHaveCount(2)
        ->and((int) DB::selectOne("select count(*) as n from ai_requests where status = 'rejected_sensitive'")->n)->toBe($before + 2)
        ->and(collect($rows)->pluck('feature')->all())->toContain('iperc_suggestion')
        ->and(implode(' ', collect($rows)->pluck('input_summary')->all()))->not->toContain('diabetes')->not->toContain('hipertensi');
    expect($this->getJson('/api/v1/iaa/usage', $this->h)->json('data.used'))->toBe($used);
});

it('SCR-IAA-03: lee un informe de monitoreo y al aceptarlo completa la campaña y registra las mediciones en borrador', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $agent = DB::selectOne('select id, default_unit from agent_types where deleted_at is null order by default_unit nulls last limit 1');
    $unit = $agent->default_unit ?: 'dB';
    $site = DB::selectOne('select id from sites where company_id = ? order by is_main desc limit 1', [HUAYLAS_ID])->id;
    $code = 'PMI-'.random_int(1000, 999999);
    DB::insert('insert into monitoring_points (company_id, site_id, agent_type_id, code, name) values (?, ?, ?, ?, ?)', [HUAYLAS_ID, $site, $agent->id, $code, 'Nave de prensas']);
    DB::insert("insert into exposure_limits (company_id, agent_type_id, limit_type, limit_value, unit, valid_from) values (?, ?, 'TWA', 85, ?, '2030-01-01')", [HUAYLAS_ID, $agent->id, $unit]);
    $camp = DB::selectOne("insert into monitoring_campaigns (company_id, title, year, status) values (?, 'Campaña informe IA', 2031, 'planned') returning id", [HUAYLAS_ID])->id;

    $pdf = pendPdf(['INFORME DE MONITOREO OCUPACIONAL', 'Laboratorio: Acustica Andina SAC', 'RUC: 20512345678', 'Acreditacion INACAL: LE-123',
        'Periodo: del 01/02/2031 al 05/02/2031', "{$code} Nave de prensas 03/02/2031 78.5 {$unit}"]);
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('informe.pdf', $pdf), 'module' => 'MAG'], $this->h + ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $r = $this->postJson('/api/v1/iaa/document/read', ['file_id' => $file, 'kind' => 'monitoring', 'campaign_id' => $camp], $this->h);
    expect($r->status())->toBe(201, $r->getContent());
    $p = $r->json('data.suggestion.payload');
    expect($p['provider_name'])->toBe('Acustica Andina SAC')->and($p['provider_ruc'])->toBe('20512345678')->and($p['starts_on'])->toBe('2031-02-01')
        ->and($p['ends_on'])->toBe('2031-02-05')->and($p['readings'])->toHaveCount(1)->and($p['readings'][0]['value'])->toEqual(78.5);

    $a = $this->postJson('/api/v1/iaa/suggestions/'.$r->json('data.suggestion.id').'/accept', [], $this->h);
    expect($a->status())->toBe(200, $a->getContent());
    expect($a->json('data.measurements'))->toBe(1);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $c = DB::selectOne('select provider_name, provider_ruc, report_file_id from monitoring_campaigns where id = ?', [$camp]);
    expect($c->provider_name)->toBe('Acustica Andina SAC')->and($c->report_file_id)->toBe($file);
    expect(DB::selectOne('select status, value from measurements where campaign_id = ? and deleted_at is null', [$camp]))->status->toBe('draft')->value->toEqual(78.5);
});

it('SCR-IAA-03: lee un documento de una contratista y al aceptarlo lo registra como presentado', function () {
    $ruc = '20'.random_int(100000000, 999999999);
    $ctr = $this->postJson('/api/v1/records/CTR/contractors', ['ruc' => $ruc, 'legal_name' => 'Contrata IAA SAC'], $this->h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $req = DB::selectOne("insert into contractor_requirements (company_id, applies_to, requirement_code, name, document_kind) values (?, 'company', ?, 'Constancia de capacitacion en trabajos verticales', 'certificate') returning id",
        [HUAYLAS_ID, 'IAA-'.random_int(1000, 99999)])->id;

    $pdf = pendPdf(['CONSTANCIA DE CAPACITACION EN TRABAJOS VERTICALES', "Empresa: Contrata IAA SAC RUC {$ruc}", 'Fecha de emision: 10/01/2031', 'Fecha de vencimiento: 10/01/2032']);
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->createWithContent('constancia.pdf', $pdf), 'module' => 'CTR'], $this->h + ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $r = $this->postJson('/api/v1/iaa/document/read', ['file_id' => $file, 'kind' => 'contractor'], $this->h);
    expect($r->status())->toBe(201, $r->getContent());
    expect($r->json('data.suggestion.payload'))->toMatchArray(['contractor_id' => $ctr, 'requirement_id' => $req, 'issued_on' => '2031-01-10', 'expires_on' => '2032-01-10']);

    $a = $this->postJson('/api/v1/iaa/suggestions/'.$r->json('data.suggestion.id').'/accept', [], $this->h);
    expect($a->status())->toBe(200, $a->getContent());
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select contractor_id, requirement_id, file_id, expires_on, status from contractor_documents where id = ?', [$a->json('data.document_id')]))
        ->contractor_id->toBe($ctr)->file_id->toBe($file)->expires_on->toBe('2032-01-10');
});

it('SCR-IAA-04: sugiere cursos por persona y por empresa compradora y van a la bandeja del aula sin enviarse', function () {
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $area = DB::selectOne('select id from areas where deleted_at is null and company_id = ? limit 1', [HUAYLAS_ID])->id;
    $pos = $this->postJson('/api/v1/records/TEN/positions', ['code' => 'P-'.substr(md5(uniqid()), 0, 5), 'name' => 'Montajista de andamios', 'area_id' => $area], $this->h)->assertCreated()->json('data.id');
    $worker = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(60000000, 69999999), 'first_name' => 'Persona', 'paternal_last_name' => 'Curso',
        'current_position_id' => $pos], $this->h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $mk = fn (string $title, string $aud) => DB::selectOne("insert into courses (company_id, code, title, target_audience, status, published_at) values (?, ?, ?, ?, 'published', now()) returning id",
        [HUAYLAS_ID, 'IAP-'.substr(md5(uniqid()), 0, 6), $title, $aud])->id;
    $forPerson = $mk('Curso para montajistas', 'Montajista de andamios');

    $s = collect($this->postJson('/api/v1/iaa/courses/suggest', ['scope' => 'person', 'worker_id' => $worker], $this->h)->assertCreated()->json('data.suggestions'))
        ->firstWhere('payload.course_id', $forPerson);
    expect($s)->not->toBeNull()->and($s['payload']['scope'])->toBe('person')->and($s['rationale'])->toContain('montajista');
    $this->postJson("/api/v1/iaa/suggestions/{$s['id']}/accept", [], $this->h)->assertOk()->assertJsonPath('data.recommendations', 1);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select target_scope, status, sent_at, worker_id from course_recommendations where course_id = ?', [$forPerson]))
        ->target_scope->toBe('person')->status->toBe('suggested')->sent_at->toBeNull()->worker_id->toBe($worker);

    // Empresa compradora: sus participantes llevaron un curso de soldadura; se sugiere otro relacionado que aún no compró.
    $ruc = '20'.random_int(100000000, 999999999);
    $base = $mk('Soldadura segura nivel basico', 'Soldadores');
    $other = $mk('Soldadura segura en espacios confinados', 'Soldadores');
    $xl = DB::selectOne("insert into external_learners (company_id, document_type, document_number, document_number_hash, document_last4, first_name, last_name, email, buyer_company_ruc,
                           buyer_company_name, data_consent_at, consent_text_version, source, status)
                         values (?, 'DNI', '00000000', decode(md5(random()::text), 'hex'), '0000', 'Ana', 'Externa', 'ana@externa.test', ?, 'Compradora IAA SAC', now(), 'v1', 'manual', 'active') returning id",
        [HUAYLAS_ID, $ruc])->id;
    DB::insert("insert into course_enrollments (company_id, course_id, external_learner_id, source, status) values (?, ?, ?, 'manual', 'enrolled')", [HUAYLAS_ID, $base, $xl]);

    $b = collect($this->postJson('/api/v1/iaa/courses/suggest', ['scope' => 'buyer_company', 'buyer_company_ruc' => $ruc], $this->h)->assertCreated()->json('data.suggestions'))
        ->firstWhere('payload.course_id', $other);
    expect($b)->not->toBeNull()->and($b['payload']['buyer_company_name'])->toBe('Compradora IAA SAC');
    $this->postJson("/api/v1/iaa/suggestions/{$b['id']}/accept", [], $this->h)->assertOk();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select target_scope, status, buyer_company_ruc, worker_id from course_recommendations where course_id = ?', [$other]))
        ->target_scope->toBe('buyer_company')->status->toBe('suggested')->buyer_company_ruc->toBe($ruc)->worker_id->toBeNull();
    $this->postJson('/api/v1/iaa/courses/suggest', ['scope' => 'buyer_company', 'buyer_company_ruc' => '20999999991'], $this->h)->assertNotFound();
});

it('§11: el consumo muestra la tasa de aceptación por caso de uso', function () {
    [$position, $matrix] = pendMatrix($this);
    $s = $this->postJson('/api/v1/iaa/iperc/suggest', ['position_id' => $position, 'matrix_id' => $matrix, 'task' => 'Trabajo en altura sobre andamio'], $this->h)->json('data.suggestions');
    expect(count($s))->toBeGreaterThan(1);
    $this->postJson("/api/v1/iaa/suggestions/{$s[0]['id']}/accept", [], $this->h)->assertOk();
    $this->postJson("/api/v1/iaa/suggestions/{$s[1]['id']}/reject", [], $this->h)->assertOk();

    $case = collect($this->getJson('/api/v1/iaa/usage', $this->h)->assertOk()->json('data.cases'))->first(fn ($c) => $c['feature'] === 'iperc_suggestion' && $c['module_code'] === 'IPC');
    expect($case)->not->toBeNull()->and($case['accepted'] + $case['edited'])->toBeGreaterThanOrEqual(1)->and($case['rejected'])->toBeGreaterThanOrEqual(1)
        ->and($case['acceptance_pct'])->toBe((int) round(100 * ($case['accepted'] + $case['edited']) / ($case['accepted'] + $case['edited'] + $case['rejected'])));
});

it('§12: sugiere pasos de ATS con peligros y controles y marca las secciones del RISST que el borrador incluye', function () {
    $site = collect($this->getJson('/api/v1/records/ATS/ats_forms/options/site_id', $this->h)->json('data'))->first()['id'];
    $ats = $this->postJson('/api/v1/records/ATS/ats_forms', ['task' => 'Trabajo en altura sobre andamio', 'site_id' => $site, 'performed_on' => now()->toDateString()], $this->h)
        ->assertCreated()->json('data.id');
    $r = $this->postJson('/api/v1/iaa/ats/suggest', ['ats_form_id' => $ats], $this->h);
    expect($r->status())->toBe(201, $r->getContent());
    $s = $r->json('data.suggestions');
    expect($s)->not->toBeEmpty()->and($s[0]['payload']['controls'])->not->toBe('');
    $this->postJson("/api/v1/iaa/suggestions/{$s[0]['id']}/accept", [], $this->h)->assertOk()->assertJsonPath('data.updated', false);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $step = DB::selectOne('select id, hazards from ats_steps where ats_form_id = ? and deleted_at is null', [$ats]);
    expect($step->hazards)->toBe($s[0]['payload']['hazards']);
    // Para un paso que ya existe, lo aceptado se suma a lo que tiene.
    $s2 = $this->postJson('/api/v1/iaa/ats/suggest', ['ats_form_id' => $ats, 'step_id' => $step->id], $this->h)->assertCreated()->json('data.suggestions');
    $pick = collect($s2)->first(fn ($x) => $x['payload']['hazards'] !== $step->hazards) ?? $s2[0];
    // (los controles se acortan al aceptar para que el paso no pase de 500 caracteres)
    $ac = $this->postJson("/api/v1/iaa/suggestions/{$pick['id']}/accept", ['step' => ['controls' => 'EPP: arnés con línea de vida']], $this->h);
    expect($ac->status())->toBe(200, $ac->getContent());
    expect($ac->json('data.updated'))->toBeTrue()->and($ac->json('data.status'))->toBe('edited_accepted');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select hazards from ats_steps where id = ?', [$step->id])->hazards)->toContain($step->hazards)->toContain($pick['payload']['hazards']);

    // RIS: el borrador que nombra todas las secciones mínimas queda con todas marcadas y puede ir a revisión.
    $all = $this->getJson('/api/v1/ris/overview', $this->h)->assertOk()->json('data.sections');
    $v = $this->postJson('/api/v1/records/RIS/risst_versions', ['title' => 'RISST IA', 'content_html' => '<h2>'.implode('</h2><p>Texto.</p><h2>', $all).'</h2>'], $this->h)->assertCreated()->json('data.id');
    $o = $this->postJson('/api/v1/iaa/risst/outline', ['risst_version_id' => $v], $this->h);
    expect($o->status())->toBe(201, $o->getContent());
    expect($o->json('data.missing'))->toBe([])->and($o->json('data.suggestion.payload.content_outline'))->toHaveCount(count($all));
    $this->postJson('/api/v1/iaa/suggestions/'.$o->json('data.suggestion.id').'/accept', [], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/RIS/risst_versions/{$v}", ['status' => 'submitted'], $this->h)->assertOk();

    $empty = $this->postJson('/api/v1/records/RIS/risst_versions', ['title' => 'RISST corto', 'content_html' => '<p>Texto breve sin secciones del reglamento.</p>'], $this->h)->assertCreated()->json('data.id');
    expect($this->postJson('/api/v1/iaa/risst/outline', ['risst_version_id' => $empty], $this->h)->assertCreated()->json('data.missing'))->not->toBeEmpty();
});

it('§9: los estados de la solicitud y de la sugerencia son los de la ficha', function () {
    $checks = collect(DB::select("select conname, pg_get_constraintdef(oid) as def from pg_constraint
                                    where conname in ('ai_requests_status_check', 'ai_suggestions_status_check')"))->pluck('def', 'conname');
    foreach (['queued', 'running', 'completed', 'failed', 'rejected_sensitive'] as $s) {
        expect($checks['ai_requests_status_check'])->toContain("'{$s}'");
    }
    foreach (['pending', 'accepted', 'edited_accepted', 'discarded'] as $s) {
        expect($checks['ai_suggestions_status_check'])->toContain("'{$s}'");
    }
    expect($checks['ai_requests_status_check'])->not->toContain("'blocked'")
        ->and($checks['ai_suggestions_status_check'])->not->toContain("'partially_accepted'")->not->toContain("'rejected'")->not->toContain("'expired'");
});
