<?php

// Historias pendientes de Proyectos, grupo 1: ACT-05 y AMB-03 (por sede), PAS-03 (avance por área), CON-05 (empresas cliente de la
// consultora), TEN-03 (representante legal en la ficha), REG-03 (el comité firma el registro) y SUN-03 (enlace del inspector con clave).
// MOC-03 (PETS y capacitaciones al cerrar el cambio) está en ImprovementTest.

use App\Core\Auth\Permissions;
use App\Modules\REC\RecordsService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function g1Xlsx($response): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'g1');
    file_put_contents($tmp, $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent());
    $zip = new ZipArchive;
    $zip->open($tmp);
    $xml = (string) $zip->getFromName('xl/sharedStrings.xml').(string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($tmp);

    return $xml;
}

function g1Company(): object
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $c = DB::selectOne('select legal_rep_document from companies where id = ?', [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");

    return $c;
}

it('el reporte de actos y condiciones agrupa también por sede (ACT-05)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $xml = g1Xlsx($this->get('/api/v1/act/report.xlsx', $h)->assertOk());
    expect($xml)->toContain('Por sede')->toContain('Por área')->toContain('Por canal');
});

it('el reporte de residuos va por sede, tipo y mes (AMB-03)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'AMB'", [HUAYLAS_ID]);
    Permissions::flush();
    $xml = g1Xlsx($this->get('/api/v1/amb/reports.xlsx?kind=waste&year='.date('Y'), $h)->assertOk());
    expect($xml)->toContain('Residuos por sede, tipo y mes')->toContain('Sede');
});

it('el avance del programa anual trae el detalle por área (PAS-03)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $r = $this->getJson('/api/v1/pas/progress', $h)->assertOk()->json('data');
    if ($r === null) {
        $this->markTestSkipped('La empresa de prueba no tiene programa anual.');
    }
    expect($r)->toHaveKey('by_area')->and($r['by_area'])->toBeArray();
});

it('la lista de cuentas cuenta las empresas cliente por invitación de la consultora (CON-05)', function () {
    $acc = collect($this->getJson('/api/v1/internal/accounts', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk()->json('data'))->first();
    expect($acc)->toHaveKey('invited_clients');
});

it('la ficha de la empresa guarda el representante legal con su documento cifrado (TEN-03)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->patchJson('/api/v1/ten/company', ['legal_rep_name' => 'Ana Representante', 'legal_rep_document' => '12'], $h)->assertStatus(422)->assertJsonValidationErrors('legal_rep_document');
    $res = $this->patchJson('/api/v1/ten/company', ['legal_rep_name' => 'Ana Representante', 'legal_rep_document' => '40404040'], $h);
    $res->assertOk();
    $c = $res->json('data.company');
    expect($c)->toBeArray((string) $res->getContent());
    expect($c['legal_rep_name'])->toBe('Ana Representante')->and($c['legal_rep_document'])->toBe('****4040');
    $raw = g1Company()->legal_rep_document;
    expect($raw)->not->toContain('40404040')->and(RecordsService::decryptValue($raw))->toBe('40404040');
    // Reenviar lo que muestra la ficha (****4040) no cambia el documento guardado.
    $this->patchJson('/api/v1/ten/company', ['legal_rep_name' => 'Ana Representante', 'legal_rep_document' => null], $h)->assertOk();
    expect(RecordsService::decryptValue(g1Company()->legal_rep_document))->toBe('40404040');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $log = DB::selectOne("select changes::text as c from audit_logs where entity_type = 'companies' and entity_id = ? order by created_at desc limit 1", [HUAYLAS_ID]);
    expect((string) $log?->c)->not->toContain('40404040');
});

it('el registro obligatorio pide la firma de los miembros del comité elegidos (REG-03)', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $member = DB::connection('platform')->selectOne("select id from users where email = 'esencial@escudo.test'")->id;
    $role = DB::connection('platform')->selectOne("select id from roles where code = 'committee_member' limit 1")->id;
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $other = DB::selectOne('select id from memberships where user_id = ? and company_id = ?', [$member, HUAYLAS_ID]);
    if ($other) {
        DB::update("update memberships set role_id = ?, status = 'active' where id = ?", [$role, $other->id]);
    } else {
        DB::insert("insert into memberships (company_id, user_id, role_id, status) values (?, ?, ?, 'active')", [HUAYLAS_ID, $member, $role]);
    }
    DB::select("select set_config('app.company_id', '', false)");
    Permissions::flush();

    $signer = '01900000-0000-7000-8000-000000000303';
    $q = ['from' => '2025-01-01', 'to' => '2025-01-31', 'signer_user_id' => $signer];
    // Alguien sin el rol de comité no firma como comité.
    $this->postJson('/api/v1/reg/inspections/generate', $q + ['committee_user_ids' => ['01900000-0000-7000-8000-000000000302']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('committee_user_ids');
    $panel = $this->getJson('/api/v1/reg/panel', $h)->json('data');
    expect(collect($panel['committee'] ?? [])->pluck('id'))->toContain($member);
    $v = $this->postJson('/api/v1/reg/inspections/generate', $q + ['committee_user_ids' => [$member]], $h)->assertCreated()->json('data');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $roles = array_column(DB::select("select role_in_document from signature_requests where subject_type = 'register_exports' and subject_id = ? order by sequence_order", [$v['id']]), 'role_in_document');
    expect($roles)->toBe(['responsible', 'committee_member']);
});

it('el enlace del inspector puede pedir una clave aparte (SUN-03)', function () {
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $d = $this->postJson('/api/v1/records/SUN/inspection_dossiers', ['title' => 'Expediente con clave', 'period_from' => '2026-01-01', 'period_to' => '2026-12-31'], $h)->json('data.id');
    sunBuild($d, [], $h);
    $this->postJson("/api/v1/sun/dossiers/{$d}/share", ['days' => 3, 'password' => '123'], $h)->assertStatus(422)->assertJsonValidationErrors('password');
    $share = $this->postJson("/api/v1/sun/dossiers/{$d}/share", ['days' => 3, 'password' => 'clave-segura'], $h)->assertCreated()->json('data');
    approveShareLink($share['id'], ANDINAS_ID);
    [$company, $token] = array_slice(explode('/', $share['url']), -2);
    $this->getJson("/api/v1/public/sun/{$company}/{$token}")->assertStatus(401)->assertJsonPath('type', 'password_required');
    $this->getJson("/api/v1/public/sun/{$company}/{$token}", ['X-Dossier-Key' => 'otra-clave'])->assertStatus(401)->assertJsonPath('type', 'password_invalid');
    $this->getJson("/api/v1/public/sun/{$company}/{$token}", ['X-Dossier-Key' => 'clave-segura'])->assertOk()->assertJsonPath('data.dossier.title', 'Expediente con clave');
    $links = $this->getJson("/api/v1/sun/dossiers/{$d}/share-links", $h)->json('data');
    expect(collect($links)->firstWhere('id', $share['id'])['has_password'])->toBeTrue();
});
