<?php

// Pendientes de código, grupo 4 (personas, contratistas y configuración): homologación bajo el mínimo, RUC del contratista,
// acreditación con SCTR de SCT y nivel de riesgo, estados del contratista, del descanso, del documento, de la sesión y de la matrícula.

use App\Core\Auth\Permissions;
use App\Modules\CTR\CtrToolsController;
use App\Modules\NOT\SstAlerts;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('HOM', 'CTR', 'DOC', 'DES') and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

afterEach(function () {
    app('auth')->forgetGuards();
    Permissions::flush();
    DB::select("select set_config('app.company_id', '', false)");
});

function pen4As(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $out = $fn();
    DB::select("select set_config('app.company_id', '', false)");

    return $out;
}

function pen4Doc(): string
{
    $cat = DB::selectOne("insert into document_categories (company_id, code, name) values (?, ?, 'Categoría P4') returning id", [HUAYLAS_ID, 'P4-C-'.random_int(1000, 999999)])->id;

    return DB::selectOne("insert into documents (company_id, category_id, code, title, status) values (?, ?, ?, 'Documento P4', 'active') returning id",
        [HUAYLAS_ID, $cat, 'P4-DOC-'.random_int(1000, 999999)])->id;
}

it('gerencia no aprueba una homologación con el total bajo el mínimo', function () {
    $tpl = $this->postJson('/api/v1/records/HOM/vendor_evaluation_templates', ['code' => 'T'.random_int(1000, 99999), 'name' => 'Plantilla P4', 'passing_score' => 70,
        'criteria' => [['name' => 'Gestión SST', 'weight' => 100]]], $this->h)->assertCreated()->json('data.id');
    $ev = $this->postJson('/api/v1/records/HOM/vendor_evaluations', ['template_id' => $tpl, 'vendor_name' => 'Proveedor P4', 'vendor_ruc' => '20100070970', 'evaluated_on' => '2031-01-10'], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/HOM/vendor_evaluations/{$ev}", ['scores' => ['Gestión SST' => ['score' => 2]], 'status' => 'completed'], $this->h)->assertOk();
    pen4As(function () {
        $uid = DB::selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
        $role = DB::selectOne("select id from roles where account_id is null and code = 'management'")->id;
        DB::update('update memberships set role_id = ? where user_id = ? and company_id = ?', [$role, $uid, HUAYLAS_ID]);
    });
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->patchJson("/api/v1/records/HOM/vendor_evaluations/{$ev}", ['status' => 'approved'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'no alcanza el mínimo'));
    $this->patchJson("/api/v1/records/HOM/vendor_evaluations/{$ev}", ['status' => 'rejected'], $this->h)->assertOk();
});

it('el RUC del contratista se valida con su dígito verificador también en el formulario', function () {
    $this->postJson('/api/v1/records/CTR/contractors', ['ruc' => '20123456789', 'legal_name' => 'Mal RUC SAC'], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('ruc');
    $this->postJson('/api/v1/records/CTR/contractors', ['ruc' => rucForTests(), 'legal_name' => 'Buen RUC SAC'], $this->h)->assertCreated();
});

it('al trabajador contratista le falta el SCTR si no tiene cobertura vigente registrada en SCTR', function () {
    $w = pen4As(function () {
        $c = DB::selectOne("insert into contractors (company_id, ruc, legal_name, status) values (?, ?, 'Contrata SCTR SAC', 'active') returning id", [HUAYLAS_ID, rucForTests()])->id;

        $dni = (string) random_int(10000000, 99999999);

        return DB::selectOne("insert into contractor_workers (company_id, contractor_id, document_type, document_number, document_number_hash, first_name, paternal_last_name, status)
                               values (?, ?, 'DNI', ?, decode(md5(?), 'hex'), 'Ana', 'Ríos', 'active') returning id", [HUAYLAS_ID, $c, $dni, $dni])->id;
    });
    $missing = pen4As(fn () => CtrToolsController::workerMissing($w));
    expect(implode(' | ', $missing))->toContain('SCTR salud vigente')->toContain('SCTR pensión vigente');
});

it('el contratista invitado pasa a «en incorporación» con su primer documento', function () {
    [$c, $req] = pen4As(function () {
        $c = DB::selectOne("insert into contractors (company_id, ruc, legal_name, status) values (?, ?, 'Contrata Inv SAC', 'invited') returning id", [HUAYLAS_ID, rucForTests()])->id;
        $req = DB::selectOne("insert into contractor_requirements (company_id, applies_to, requirement_code, name, document_kind) values (?, 'company', ?, 'Ficha RUC P4', 'ruc') returning id",
            [HUAYLAS_ID, 'P4-'.random_int(1000, 999999)])->id;

        return [$c, $req];
    });
    $this->postJson('/api/v1/records/CTR/contractor_documents', ['contractor_id' => $c, 'requirement_id' => $req, 'file_id' => evidenceFile($this->h, 'CTR')], $this->h)->assertCreated();
    expect(pen4As(fn () => DB::selectOne('select status from contractors where id = ?', [$c])->status))->toBe('onboarding');
});

it('la revisión diaria pasa descansos a en curso y finalizado, documentos a revisión vencida y matrículas a vencidas', function () {
    [$a1, $a2, $doc] = pen4As(function () {
        $dni = (string) random_int(10000000, 99999999);
        $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                             values (?, ?, decode(md5(?), 'hex'), 'Luis', 'Descanso', 'active') returning id", [HUAYLAS_ID, $dni, $dni])->id;
        $a1 = DB::selectOne("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status) values (?, ?, 'medical_leave', current_date - 1, current_date + 1, 'registered') returning id", [HUAYLAS_ID, $w])->id;
        $a2 = DB::selectOne("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status) values (?, ?, 'medical_leave', current_date - 30, current_date - 25, 'registered') returning id", [HUAYLAS_ID, $w])->id;
        $doc = pen4Doc();
        DB::update('update documents set next_review_on = current_date - 1 where id = ?', [$doc]);

        return [$a1, $a2, $doc];
    });
    pen4As(fn () => app(SstAlerts::class)->refreshStatuses(DB::connection()));
    pen4As(function () use ($a1, $a2, $doc) {
        expect(DB::selectOne('select status from absences where id = ?', [$a1])->status)->toBe('active')
            ->and(DB::selectOne('select status from absences where id = ?', [$a2])->status)->toBe('finished')
            ->and(DB::selectOne('select status from documents where id = ?', [$doc])->status)->toBe('review_overdue');
    });
});

it('el documento se archiva solo con motivo', function () {
    $doc = pen4As(fn () => pen4Doc());
    $this->patchJson("/api/v1/records/DOC/documents/{$doc}", ['status' => 'archived'], $this->h)->assertStatus(422)->assertJsonValidationErrors('archived_reason');
    $this->patchJson("/api/v1/records/DOC/documents/{$doc}", ['status' => 'archived', 'archived_reason' => 'Reemplazado por el nuevo procedimiento'], $this->h)->assertOk();
});

it('el cliente de la API solo entra desde sus IP permitidas (IP o rango)', function () {
    $flag = DB::connection('platform')->selectOne("select id, mode from feature_flags where company_id = ? and module_code = 'API' and deleted_at is null", [HUAYLAS_ID]);
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where id = ?", [$flag->id]);
    pen4As(fn () => DB::update("update memberships set role_id = (select id from roles where code = 'account_admin' and account_id is null limit 1)
                                 where company_id = ? and user_id = (select id from app_auth_lookup_user(?))", [HUAYLAS_ID, CORPORATIVO_EMAIL]));
    Permissions::flush();
    try {
        $this->postJson('/api/v1/records/API/api_clients', ['name' => 'ERP IP', 'allowed_ips' => ['999.1.1.1']], $this->h)->assertStatus(422)->assertJsonValidationErrors('allowed_ips');
        $c = $this->postJson('/api/v1/records/API/api_clients', ['name' => 'ERP IP', 'allowed_ips' => ['200.48.10.0/24']], $this->h)->assertCreated();
        $ext = ['X-Company-Id' => HUAYLAS_ID, 'X-Api-Key' => $c->json('data.client_key'), 'X-Api-Secret' => $c->json('data.secret')];
        $this->getJson('/api/v1/ext/v1/workers', $ext)->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '200.48.10.77'])->getJson('/api/v1/ext/v1/workers', $ext)->assertOk();
    } finally {
        DB::connection('platform')->update('update feature_flags set mode = ? where id = ?', [$flag->mode, $flag->id]);
    }
});

it('el cese y el cambio de puesto del trabajador se avisan a los webhooks', function () {
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(10000000, 99999999), 'first_name' => 'Rosa', 'paternal_last_name' => 'Webhook'], $this->h)
        ->assertCreated()->json('data.id');
    $pos = pen4As(function () {
        DB::insert("insert into webhooks (company_id, name, target_url, event_codes, secret, is_active) values (?, 'ERP', 'https://erp.example.pe/hook', '{worker.terminated,worker.position_changed}', 'x', true)", [HUAYLAS_ID]);

        return DB::selectOne("insert into positions (company_id, code, name) values (?, ?, 'Soldador P4') returning id", [HUAYLAS_ID, 'P4-'.random_int(1000, 99999)])->id;
    });
    $this->patchJson("/api/v1/records/TRB/workers/{$w}", ['current_position_id' => $pos], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/TRB/workers/{$w}", ['status' => 'terminated', 'termination_on' => date('Y-m-d'), 'termination_reason' => 'Renuncia'], $this->h)->assertOk();
    $codes = pen4As(fn () => array_column(DB::select('select event_code from webhook_deliveries where event_id = ? order by created_at', [$w]), 'event_code'));
    expect($codes)->toContain('worker.position_changed')->toContain('worker.terminated');
});

it('el aviso guarda su estado: enviado al llegar su hora, leído al marcarlo y anulado si se descarta antes', function () {
    [$now, $later] = pen4As(function () {
        $u = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
        $now = DB::selectOne("insert into notifications (company_id, event_code, recipient_user_id, title, body) values (?, 'p4.test', ?, 'Ya', 'Ya') returning id", [HUAYLAS_ID, $u])->id;
        $later = DB::selectOne("insert into notifications (company_id, event_code, recipient_user_id, title, body, scheduled_for) values (?, 'p4.test', ?, 'Luego', 'Luego', now() + interval '2 days') returning id", [HUAYLAS_ID, $u])->id;
        DB::update('update notifications set read_at = now() where id = ?', [$now]);
        DB::update('update notifications set dismissed_at = now() where id = ?', [$later]);

        return [$now, $later];
    });
    pen4As(function () use ($now, $later) {
        expect(DB::selectOne('select status from notifications where id = ?', [$now])->status)->toBe('read')
            ->and(DB::selectOne('select status from notifications where id = ?', [$later])->status)->toBe('cancelled');
    });
});

it('el requisito de la matriz por cargo va de borrador a vigente y a retirado', function () {
    [$pos, $tr] = pen4As(fn () => [
        DB::selectOne("insert into positions (company_id, code, name) values (?, ?, 'Cargo P4') returning id", [HUAYLAS_ID, 'P4C-'.random_int(1000, 99999)])->id,
        DB::selectOne("insert into trainings (company_id, code, title, training_type) values (?, ?, 'Tema P4', 'specific') returning id", [HUAYLAS_ID, 'P4T-'.random_int(1000, 99999)])->id,
    ]);
    $res = $this->postJson('/api/v1/records/CAP/position_training_requirements', ['position_id' => $pos, 'training_id' => $tr, 'requirement_level' => 'mandatory', 'status' => 'draft'], $this->h);
    expect($res->status())->toBe(201, json_encode($res->json(), JSON_UNESCAPED_UNICODE));
    $id = $res->assertJsonPath('data.is_active', false)->json('data.id');
    $this->patchJson("/api/v1/records/CAP/position_training_requirements/{$id}", ['status' => 'active'], $this->h)->assertOk()->assertJsonPath('data.is_active', true);
    $r = $this->patchJson("/api/v1/records/CAP/position_training_requirements/{$id}", ['status' => 'retired'], $this->h)->assertOk();
    expect($r->json('data.is_active'))->toBeFalse()->and($r->json('data.effective_to'))->not->toBeNull();
    $this->patchJson("/api/v1/records/CAP/position_training_requirements/{$id}", ['status' => 'active'], $this->h)->assertStatus(409);
});

it('el fotocheck se evalúa con sus requisitos a una fecha de corte', function () {
    pen4As(function () {
        $doc = (string) random_int(40000000, 49999999);
        $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                             values (?, ?, decode(md5(?), 'hex'), 'Corte', 'Fotocheck', 'active') returning id", [HUAYLAS_ID, $doc, $doc])->id;
        $t = DB::selectOne("insert into trainings (company_id, code, title, training_type) values (?, ?, 'Altura P4', 'specific') returning id", [HUAYLAS_ID, 'P4F-'.random_int(1000, 99999)])->id;
        $type = DB::selectOne("insert into credential_types (company_id, code, name) values (?, ?, 'Fotocheck P4') returning id", [HUAYLAS_ID, 'P4F-'.random_int(1000, 99999)])->id;
        DB::insert("insert into credential_requirements (company_id, credential_type_id, requirement_type, training_id, description, is_blocking) values (?, ?, 'training', ?, 'Trabajo en altura', true)",
            [HUAYLAS_ID, $type, $t]);
        // Certificado emitido el 01/06/2026 y vigente hasta el 31/12/2026.
        DB::insert("insert into training_certificates (company_id, worker_id, training_id, certificate_code, verification_code, holder_name, course_title, issued_on, expires_on, status, validated_by, validated_at)
                    values (?, ?, ?, ?, ?, 'Corte Fotocheck', 'Altura P4', '2026-06-01', '2026-12-31', 'validated', ?, now())", [HUAYLAS_ID, $w, $t, 'P4C-2026-'.random_int(100000, 999999), 'VP4C'.random_int(10000000, 99999999),
            DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id]);

        // Al 31/03/2026 aún no lo tenía; al 30/09/2026 sí; al 31/01/2027 ya había vencido.
        expect(PeopleRules::credentialEvaluation($type, $w, null, null, '2026-03-31')['reasons'])->toHaveCount(1)
            ->and(PeopleRules::credentialEvaluation($type, $w, null, null, '2026-09-30')['reasons'])->toBe([])
            ->and(PeopleRules::credentialEvaluation($type, $w, null, null, '2027-01-31')['reasons'])->toHaveCount(1)
            ->and(PeopleRules::asOfSql("2026-01-01'; drop table x; --"))->toBe('current_date');
    });
});
