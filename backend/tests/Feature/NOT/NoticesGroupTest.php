<?php

// Avisos que faltaban según la tabla §10 de cada ficha: responsable asignado de leads y solicitudes (M-WEB), cambio de
// subencargados en la campana (M-WEB), acreditación suspendida por un documento vencido (M-CTR), evidencia ISO de registro
// sin revisar (RN-ISO-03), alerta informativa bajo el umbral de Comité (M-TEN §7) y certificado al participante externo (M-CAP).

use App\Modules\AUL\LearnerMail;
use App\Modules\CTR\ExpiryAlerts;
use App\Modules\NOT\FichaEvents;
use App\Modules\NOT\SstAlerts;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    app('auth')->forgetGuards();
    Mail::fake();
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

it('avisa por correo y en la campana del panel a quien le asignan leads o una solicitud', function () {
    $db = DB::connection('platform');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $staff = $db->selectOne("insert into users (email, full_name, is_platform_staff, platform_role, status)
                              values (?, 'Rosa Ventas', true, 'support', 'active') returning id", ['ventas-'.uniqid().'@escudo.test'])->id;
    $a = $db->table('marketing_leads')->insertGetId(['email' => 'av-a-'.uniqid().'@ejemplo.pe', 'company_name' => 'Minera Uno', 'source' => 'demo']);
    $b = $db->table('marketing_leads')->insertGetId(['email' => 'av-b-'.uniqid().'@ejemplo.pe', 'company_name' => 'Minera Dos', 'source' => 'demo']);

    $this->postJson('/api/v1/internal/site/leads/assign', ['ids' => [$a, $b], 'user_id' => $staff], $h)->assertOk();
    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->title === 'Te asignaron 2 interesados' && $m->name === 'Rosa' && collect($m->rows)->pluck(0)->contains('Minera Uno'));
    // Reasignar a la misma persona no repite el aviso.
    $this->postJson('/api/v1/internal/site/leads/assign', ['ids' => [$a], 'user_id' => $staff], $h)->assertOk();
    Mail::assertSent(SiteRequestMail::class, 1);

    $req = $db->table('demo_requests')->insertGetId(['request_type' => 'quote', 'full_name' => 'Luis Pérez', 'company_name' => 'Constructora Tres', 'email' => 'av-c-'.uniqid().'@ejemplo.pe', 'privacy_consent' => true]);
    $this->postJson("/api/v1/internal/site/requests/{$req}/assign", ['user_id' => $staff], $h)->assertOk();
    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->title === 'Te asignaron una solicitud de cotización: Constructora Tres');
    Mail::assertSent(SiteRequestMail::class, 2);

    // Quien se asigna a sí mismo no recibe correo.
    $owner = $db->selectOne('select id from users where email = ?', [ADMIN_EMAIL])->id;
    $this->postJson('/api/v1/internal/site/leads/assign', ['ids' => [$b], 'user_id' => $owner], $h)->assertOk();
    Mail::assertSent(SiteRequestMail::class, 2);

    // La campana del panel cuenta lo que tiene asignado cada persona.
    $db->update('update marketing_leads set assigned_to = ? where id = ?', [$owner, $a]);
    $db->update('update demo_requests set assigned_to = ? where id = ?', [$owner, $req]);
    $keys = collect($this->getJson('/api/v1/internal/notifications', $h)->assertOk()->json('data.items') ?? $this->getJson('/api/v1/internal/notifications', $h)->json('data'))->pluck('key');
    expect($keys)->toContain('requests_mine')->toContain('leads_mine');
});

it('el cambio de subencargados también llega a la campana de los administradores de cuenta', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    // En la base de pruebas no hay administradores de cuenta: el Jefe SST de Huaylas pasa a serlo (se revierte al terminar).
    DB::connection('pgsql')->select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::connection('pgsql')->update("update memberships set role_id = (select id from roles where code = 'account_admin') where company_id = ?
                                      and user_id = (select id from users where lower(email) = ?)", [HUAYLAS_ID, strtolower(CORPORATIVO_EMAIL)]);
    $this->postJson('/api/v1/internal/site/subprocessors/notify', ['summary' => 'Agregamos a Proveedor X para el envío de correos.'], $h)->assertOk();
    $acc = app(AccountsService::class);
    $admins = array_filter($acc->companyAdmins(HUAYLAS_ID), fn ($a) => $a['status'] === 'active');
    expect($admins)->not->toBeEmpty();
    $n = $acc->withCompany(HUAYLAS_ID, fn ($db) => (int) $db->selectOne("select count(*) as n from notifications where event_code = 'web.subprocessors_changed' and recipient_user_id = any(?::uuid[])",
        ['{'.implode(',', array_column($admins, 'user_id')).'}'])->n);
    expect($n)->toBe(count($admins));
});

it('la acreditación suspendida por un documento vencido avisa a quien la solicitó y al Jefe SST', function () {
    $db = DB::connection('pgsql');
    $db->select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $db->select("select set_config('app.contractor_id', '', false)");
    $manager = DB::connection('platform')->selectOne('select id from users where lower(email) = ?', [strtolower(CORPORATIVO_EMAIL)])->id;
    $c = $db->selectOne("insert into contractors (company_id, ruc, legal_name) values (?, '20999888771', 'Montajes Aviso SAC') returning id", [HUAYLAS_ID])->id;
    $r = $db->selectOne("insert into contractor_requirements (company_id, applies_to, requirement_code, name, is_mandatory) values (?, 'company', 'AVS', 'Póliza de responsabilidad civil', true) returning id", [HUAYLAS_ID])->id;
    $db->insert("insert into contractor_documents (company_id, contractor_id, requirement_id, status, expires_on) values (?, ?, ?, 'approved', current_date - 1)", [HUAYLAS_ID, $c, $r]);
    $acc = $db->selectOne("insert into contractor_accreditations (company_id, contractor_id, service_description, status, created_by) values (?, ?, 'Montaje de estructuras', 'accredited', ?) returning id",
        [HUAYLAS_ID, $c, $manager])->id;

    app(ExpiryAlerts::class)->forCompany($db, HUAYLAS_ID);

    $a = $db->selectOne('select status, suspended_reason from contractor_accreditations where id = ?', [$acc]);
    expect($a->status)->toBe('suspended')->and($a->suspended_reason)->toContain('Venció un documento obligatorio');
    $n = $db->selectOne("select count(*) as n, max(body) as body from notifications where event_code = 'ctr.accreditation_suspended' and subject_id = ? and recipient_user_id = ?", [$acc, $manager]);
    expect((int) $n->n)->toBe(1)->and($n->body)->toContain('Montajes Aviso SAC');
});

it('avisa la evidencia ISO de registro sin revisar y la empresa con Comité bajo el umbral', function () {
    $db = DB::connection('pgsql');
    $db->select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $clause = $db->selectOne('select id from iso_clauses where deleted_at is null limit 1')?->id;
    expect($clause)->not->toBeNull();
    $ev = $db->selectOne("insert into iso_evidences (company_id, iso_clause_id, description, source_type, last_reviewed_on, status)
                           values (?, ?, 'Registro de inspecciones de 2024', 'inspections', current_date - 400, 'implemented') returning id", [HUAYLAS_ID, $clause])->id;
    $db->insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from) values (?, 'iso_record_evidence_max_age_months', '12', 'months', 'Prueba', current_date - 1)", [HUAYLAS_ID]);
    $db->update("update companies set sst_model = 'committee' where id = ?", [HUAYLAS_ID]);
    $db->insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from) values (?, 'committee_threshold_workers', '100000', 'integer', 'Prueba', current_date - 1)", [HUAYLAS_ID]);
    $db->update("update feature_flags set mode = 'enabled' where module_code in ('ISO', 'TEN') and deleted_at is null");

    app(SstAlerts::class)->forCompany($db, HUAYLAS_ID);

    $db->select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect((int) $db->selectOne("select count(*) as n from notifications where event_code = 'iso.evidence_obsolete' and subject_id = ?", [$ev])->n)->toBeGreaterThan(0)
        ->and((int) $db->selectOne("select count(*) as n from notifications where event_code = 'ten.below_committee_threshold'")->n)->toBeGreaterThan(0);
});

it('el certificado validado de un participante externo sin cuenta le llega por correo', function () {
    $db = DB::connection('pgsql');
    $db->select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $training = $db->selectOne("insert into trainings (company_id, title, training_type) values (?, 'Trabajo en altura', 'specific') returning id", [HUAYLAS_ID])->id;
    $doc = (string) random_int(10000000, 99999999);
    $learner = $db->selectOne("insert into external_learners (company_id, document_type, document_number, document_number_hash, first_name, last_name, email, data_consent_at, consent_text_version)
                                values (?, 'DNI', ?, sha256(?::bytea), 'Carla', 'Ruiz', 'carla.externa@ejemplo.pe', now(), 'v1') returning id", [HUAYLAS_ID, $doc, $doc])->id;
    $cert = $db->selectOne("insert into training_certificates (company_id, training_id, external_learner_id, certificate_code, verification_code, holder_name, course_title, issued_on)
                             values (?, ?, ?, 'HUA-2026-990001', ?, 'Carla Ruiz', 'Trabajo en altura', current_date) returning id",
        [HUAYLAS_ID, $training, $learner, strtoupper(Str::random(16))])->id;

    FichaEvents::certificate($cert, 'validated', 'pending_validation');

    Mail::assertSent(LearnerMail::class, fn ($m) => $m->hasTo('carla.externa@ejemplo.pe') && $m->title === 'Tu certificado está listo' && str_contains($m->body, '/verificar/certificado/'));
});
