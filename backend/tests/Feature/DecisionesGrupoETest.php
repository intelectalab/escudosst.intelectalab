<?php

// Decisiones aprobadas el 22/12 (grupo E):
//  1. ATS: el trabajador de un contratista también firma con la firma asistida de «Firmas del equipo» (su número de documento y
//     su trazo; quien asiste queda como testigo). Su firma ya no se anota a mano desde el registro genérico.
//  2. DOC: el cargo de un documento a nombre de otra persona solo se registra con la hoja firmada escaneada («Papel escaneado»
//     y el archivo adjunto en evidence_file_id).

use Illuminate\Support\Facades\DB;

const DGE_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
});

/** ATS en borrador de Huaylas con un participante trabajador de contratista: [headers, ATS, participante, trabajador del contratista, DNI]. */
function dgeContractorParticipant(): array
{
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'ATS' and deleted_at is null", [HUAYLAS_ID]);
    $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
    $ats = DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, status) values (?, ?, 'Pintado de fachada', ?, current_date, 'draft') returning id",
        [HUAYLAS_ID, 'ATS-DGE-'.random_int(1000, 9999999), $site])->id;
    $ctr = DB::selectOne("insert into contractors (company_id, ruc, legal_name, status) values (?, ?, 'Contrata Firmas SAC', 'active') returning id", [HUAYLAS_ID, rucForTests()])->id;
    $dni = (string) random_int(85000000, 85999999);
    // El documento se guarda con el mismo HMAC que usa el registro de trabajadores del contratista (PeopleRules).
    $cw = DB::selectOne("insert into contractor_workers (company_id, contractor_id, document_type, document_number, document_number_hash, document_last4, first_name, paternal_last_name, status)
                          values (?, ?, 'DNI', ?, decode(?, 'hex'), ?, 'Carlos', 'Contrata', 'active') returning id",
        [HUAYLAS_ID, $ctr, $dni, hash_hmac('sha256', 'contractor-doc|DNI|'.$dni, (string) config('app.key')), substr($dni, -4)])->id;
    $p = DB::selectOne("insert into ats_participants (company_id, ats_form_id, contractor_worker_id, role) values (?, ?, ?, 'executor') returning id", [HUAYLAS_ID, $ats, $cw])->id;
    DB::select("select set_config('app.company_id', '', false)");

    return [$h, $ats, $p, $cw, $dni];
}

/** Versión vigente de un documento de Andinas y un trabajador sin cargo: [headers del Jefe SST, versión, trabajador]. */
function dgeAckSetup(): array
{
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $cat = DB::selectOne("insert into document_categories (company_id, code, name) values (?, ?, 'Procedimientos DGE') returning id", [ANDINAS_ID, 'DGE-'.random_int(1000, 9999999)])->id;
    $doc = DB::selectOne("insert into documents (company_id, category_id, code, title, status) values (?, ?, ?, 'Procedimiento DGE', 'active') returning id",
        [ANDINAS_ID, $cat, 'DGE-'.random_int(1000, 9999999)])->id;
    $v = DB::selectOne("insert into document_versions (company_id, document_id, version_number, version_label, change_summary, status, approved_at)
                         values (?, ?, 1, 'v1', 'Primera emisión', 'current', now()) returning id", [ANDINAS_ID, $doc])->id;
    $dni = (string) random_int(86000000, 86999999);
    $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                         values (?, ?, decode(md5(?), 'hex'), 'Lectora', 'GrupoE', 'active') returning id", [ANDINAS_ID, $dni, $dni])->id;
    DB::select("select set_config('app.company_id', '', false)");

    return [$h, $v, $w];
}

/** Archivo guardado de la empresa indicada (la hoja del cargo escaneada). */
function dgeFile(string $company): string
{
    DB::select("select set_config('app.company_id', ?, false)", [$company]);
    $id = DB::selectOne("insert into files (company_id, bucket, object_key, original_name, mime_type, size_bytes, status)
                          values (?, 'local', ?, 'cargo-firmado.pdf', 'application/pdf', 15, 'available') returning id", [$company, 'dge/'.uniqid().'.pdf'])->id;
    DB::select("select set_config('app.company_id', '', false)");

    return $id;
}

it('el trabajador del contratista firma el ATS con la firma asistida (documento y trazo) y quien asiste queda como testigo', function () {
    [$h, $ats, $p, $cw, $dni] = dgeContractorParticipant();

    // «Firmas del equipo» lo ofrece con la firma asistida, marcado como contratista.
    $row = collect($this->getJson("/api/v1/ats/forms/{$ats}/participants", $h)->assertOk()->json('data.participants'))->firstWhere('id', $p);
    expect($row)->toMatchArray(['assisted' => true, 'contractor' => true, 'signed' => false])->and($row['full_name'])->toContain('Carlos');

    // Sin su trazo, o con otro número de documento, no firma.
    $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'dni' => $dni], $h)->assertStatus(422)->assertJsonValidationErrors('image');
    $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'dni' => '11111111', 'image' => DGE_PNG], $h)->assertStatus(422)->assertJsonValidationErrors('dni');
    $this->postJson("/api/v1/ats/participants/{$p}/sign", ['dni' => $dni, 'image' => DGE_PNG], $h)->assertStatus(422)->assertJsonValidationErrors('assisted');

    $sig = $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'dni' => $dni, 'image' => DGE_PNG], $h)->assertCreated()->json('data.signature_id');
    $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'dni' => $dni, 'image' => DGE_PNG], $h)->assertStatus(409);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $part = DB::selectOne('select signature_id, signed_at from ats_participants where id = ?', [$p]);
    expect($part->signature_id)->toBe($sig)->and($part->signed_at)->not->toBeNull();
    $s = DB::selectOne("select method, signer_worker_id, signer_contractor_worker_id, signer_name, signer_document_masked, evidence->>'witness_user_id' as witness,
                               evidence->>'identity' as identity, evidence->>'signer_contractor_worker_id' as ev_signer from signatures where id = ?", [$sig]);
    $witness = DB::selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    expect($s)->toMatchArray(['method' => 'assisted_in_person', 'signer_worker_id' => null, 'signer_contractor_worker_id' => $cw, 'witness' => $witness,
        'identity' => 'document_stroke', 'ev_signer' => $cw, 'signer_document_masked' => '****'.substr($dni, -4)])
        ->and($s->signer_name)->toContain('Carlos Contrata');
    expect(DB::selectOne('select signer_contractor_worker_id, status from signature_requests where id = (select signature_request_id from signatures where id = ?)', [$sig]))
        ->toMatchArray(['signer_contractor_worker_id' => $cw, 'status' => 'signed']);
});

it('un trabajador del contratista bloqueado no firma el ATS', function () {
    [$h, , $p, $cw, $dni] = dgeContractorParticipant();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update contractor_workers set status = 'blocked' where id = ?", [$cw]);
    DB::select("select set_config('app.company_id', '', false)");

    $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'dni' => $dni, 'image' => DGE_PNG], $h)->assertStatus(409);
});

it('la firma del trabajador del contratista ya no se anota a mano desde el registro genérico', function () {
    [$h, $ats, $p, $cw] = dgeContractorParticipant();

    $this->patchJson("/api/v1/records/ATS/ats_participants/{$p}", ['signed_at' => now()->toIso8601String()], $h)
        ->assertStatus(422)->assertJsonValidationErrors('signed_at');
    // Tampoco se agrega ya «firmado».
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $ctr = DB::selectOne('select contractor_id from contractor_workers where id = ?', [$cw])->contractor_id;
    $dni = (string) random_int(87000000, 87999999);
    $cw2 = DB::selectOne("insert into contractor_workers (company_id, contractor_id, document_type, document_number, document_number_hash, first_name, paternal_last_name, status)
                           values (?, ?, 'DNI', ?, decode(?, 'hex'), 'Otro', 'Contrata', 'active') returning id",
        [HUAYLAS_ID, $ctr, $dni, hash_hmac('sha256', 'contractor-doc|DNI|'.$dni, (string) config('app.key'))])->id;
    DB::select("select set_config('app.company_id', '', false)");
    $this->postJson('/api/v1/records/ATS/ats_participants', ['ats_form_id' => $ats, 'contractor_worker_id' => $cw2, 'role' => 'executor', 'signed_at' => now()->toIso8601String()], $h)
        ->assertStatus(422)->assertJsonValidationErrors('signed_at');

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select signed_at from ats_participants where id = ?', [$p])->signed_at)->toBeNull();
});

it('el cargo a nombre de otra persona sin la hoja escaneada no se registra', function () {
    [$h, $v, $w] = dgeAckSetup();
    $base = ['document_version_id' => $v, 'worker_id' => $w];

    // Sin archivo.
    $this->postJson('/api/v1/records/DOC/document_acknowledgements', $base + ['method' => 'scanned_paper'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('evidence_file_id');
    // «Firma en app» o «Presencial asistido» a nombre del trabajador, sin su firma: no.
    foreach (['app_signature', 'in_person_assisted', 'qr'] as $method) {
        $this->postJson('/api/v1/records/DOC/document_acknowledgements', $base + ['method' => $method], $h)
            ->assertStatus(422)->assertJsonValidationErrors('method');
    }
    // Un archivo de otra empresa no sirve.
    $this->postJson('/api/v1/records/DOC/document_acknowledgements', $base + ['method' => 'scanned_paper', 'evidence_file_id' => dgeFile(HUAYLAS_ID)], $h)
        ->assertStatus(422);

    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(DB::selectOne('select count(*) as n from document_acknowledgements where document_version_id = ?', [$v])->n)->toBe(0);
});

it('el cargo a nombre de otra persona con «Papel escaneado» y la hoja firmada adjunta se registra', function () {
    [$h, $v, $w] = dgeAckSetup();
    $file = dgeFile(ANDINAS_ID);

    $id = $this->postJson('/api/v1/records/DOC/document_acknowledgements', ['document_version_id' => $v, 'worker_id' => $w, 'method' => 'scanned_paper', 'evidence_file_id' => $file], $h)
        ->assertCreated()->json('data.id');

    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    $ack = DB::selectOne('select method, evidence_file_id, user_id, created_by from document_acknowledgements where id = ?', [$id]);
    $registrar = DB::selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
    expect($ack)->toMatchArray(['method' => 'scanned_paper', 'evidence_file_id' => $file, 'user_id' => null, 'created_by' => $registrar]);
});
