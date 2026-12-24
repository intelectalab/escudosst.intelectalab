<?php

// Inicio del auditor externo: su acceso, su avance (abrir un registro lo cuenta), los documentos que pide y sus notas privadas.

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

function ahAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

/** Cambia de persona dentro de una misma prueba. */
function ahHeaders(string $email): array
{
    app('auth')->forgetGuards();
    Permissions::flush();
    app()->forgetInstance(CompanyContext::class);

    return authHeaders(tokenFor($email), HUAYLAS_ID);
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->inspection = ahAs(function () {
        $user = DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
        $role = DB::selectOne("select id from roles where account_id is null and code = 'external_auditor'")->id;
        DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at, expires_at, audit_period_from, audit_period_to) values (?, ?, ?, 'active', now(), now() + interval '20 days', '2031-01-01', '2031-12-31')", [HUAYLAS_ID, $user, $role]);
        $site = DB::selectOne('select id from sites where company_id = ? limit 1', [HUAYLAS_ID])->id;
        // Dos inspecciones dentro de su periodo y una fuera: la de fuera no cuenta.
        foreach (['2030-05-05', '2031-06-01', '2031-05-05'] as $day) {
            $id = DB::selectOne("insert into inspections (company_id, code, title, inspection_type, scheduled_on, status, site_id) values (?, ?, 'Inspección de prueba', 'planned', ?, 'scheduled', ?) returning id", [HUAYLAS_ID, 'AH-'.random_int(1000, 9999999), $day, $site])->id;
        }

        return $id;
    });
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('ve hasta cuándo entra y su avance solo sube al abrir registros de su periodo', function () {
    $h = ahHeaders(PROFESIONAL_EMAIL);
    $r = $this->getJson('/api/v1/dsh/home', $h)->assertOk()->json('data.role');
    $ins = fn ($r) => collect($r['progress'])->firstWhere('table', 'inspections');
    expect($r['code'])->toBe('external_auditor')->and($r['access']['from'])->toBe('2031-01-01')->and($r['access']['until'])->not->toBeNull()
        ->and($ins($r)['seen'])->toBe(0)->and($ins($r)['total'])->toBe(2);
    $this->getJson("/api/v1/records/INS/inspections/{$this->inspection}", $h)->assertOk();
    $this->getJson("/api/v1/records/INS/inspections/{$this->inspection}", $h)->assertOk();
    $r = $this->getJson('/api/v1/dsh/home', $h)->json('data.role');
    expect($ins($r)['seen'])->toBe(1)->and($r['progress'][0]['table'])->toBe('inspections');
});

it('pide un documento, el Jefe de SST lo ve y lo responde una sola vez, y el auditor recibe la respuesta', function () {
    $h = ahHeaders(PROFESIONAL_EMAIL);
    $this->postJson('/api/v1/aui/requests', ['text' => ''], $h)->assertStatus(422);
    $id = $this->postJson('/api/v1/aui/requests', ['text' => 'Acta de elección del Comité'], $h)->assertCreated()->json('data.0.id');
    // El auditor no se responde a sí mismo.
    $this->postJson("/api/v1/aui/requests/{$id}/answer", ['reply' => 'Listo'], $h)->assertForbidden();

    $m = ahHeaders(CORPORATIVO_EMAIL);
    expect($this->getJson('/api/v1/dsh/home', $m)->assertOk()->json('data.role.asked.text'))->toBe('Acta de elección del Comité');
    $this->postJson('/api/v1/aui/requests', ['text' => 'No me toca'], $m)->assertForbidden();
    $this->postJson("/api/v1/aui/requests/{$id}/answer", [], $m)->assertStatus(422);
    $this->postJson("/api/v1/aui/requests/{$id}/answer", ['reply' => 'Está en Documentos'], $m)->assertOk();
    $this->postJson("/api/v1/aui/requests/{$id}/answer", ['reply' => 'Otra vez'], $m)->assertStatus(409);

    $h = ahHeaders(PROFESIONAL_EMAIL);
    $this->getJson('/api/v1/aui/requests', $h)->assertOk()->assertJsonPath('data.0.status', 'answered')->assertJsonPath('data.0.reply', 'Está en Documentos');
    $this->getJson("/api/v1/aui/requests/{$id}/file", $h)->assertNotFound();
});

it('abre el archivo que le respondió la empresa', function () {
    $h = ahHeaders(PROFESIONAL_EMAIL);
    $id = $this->postJson('/api/v1/aui/requests', ['text' => 'Plan de emergencias'], $h)->assertCreated()->json('data.0.id');
    $m = ahHeaders(CORPORATIVO_EMAIL);
    $pdf = UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF");
    $file = $this->post('/api/v1/files', ['file' => $pdf, 'module' => 'AUI'], $m + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/aui/requests/{$id}/answer", ['file_id' => $file], $m)->assertOk()->assertJsonPath('data.0.file', 'plan.pdf');

    $h = ahHeaders(PROFESIONAL_EMAIL);
    $r = $this->get("/api/v1/aui/requests/{$id}/file", $h)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($r->streamedContent())->toStartWith('%PDF-1.4');
});

it('sus notas no las lee nadie de la empresa, ni siquiera consultando la base', function () {
    $h = ahHeaders(PROFESIONAL_EMAIL);
    $note = $this->postJson('/api/v1/aui/notes', ['body' => 'Falta la firma del acta'], $h)->assertOk()->json('data.0.id');
    $this->putJson("/api/v1/aui/notes/{$note}", ['body' => 'Falta la firma'], $h)->assertOk()->assertJsonPath('data.0.body', 'Falta la firma');
    expect($this->getJson('/api/v1/dsh/home', $h)->json('data.role.notes'))->toBe(1);

    $m = ahHeaders(CORPORATIVO_EMAIL);
    $this->getJson('/api/v1/aui/notes', $m)->assertForbidden();
    $boss = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $seen = ahAs(function () use ($boss) {
        DB::select("select set_config('app.user_id', ?, false)", [$boss]);

        return (int) DB::selectOne('select count(*) as n from auditor_notes')->n;
    });
    expect($seen)->toBe(0);

    $h = ahHeaders(PROFESIONAL_EMAIL);
    $this->deleteJson("/api/v1/aui/notes/{$note}", [], $h)->assertOk()->assertJsonCount(0, 'data');
});

it('con acceso a pocos módulos conserva su inicio, sus pedidos y sus notas, y no ve el resto', function () {
    ahAs(fn () => DB::update("update memberships set allowed_modules = '{DOC,INS}' where company_id = ? and user_id = (select id from app_auth_lookup_user(?))", [HUAYLAS_ID, PROFESIONAL_EMAIL]));
    $h = ahHeaders(PROFESIONAL_EMAIL);
    $this->getJson('/api/v1/dsh/home', $h)->assertForbidden();
    $r = $this->getJson('/api/v1/dsh/home/mine', $h)->assertOk()->json('data.role');
    expect($r['code'])->toBe('external_auditor')->and(array_diff(array_column($r['progress'], 'module'), ['DOC', 'INS']))->toBe([]);
    $this->postJson('/api/v1/aui/requests', ['text' => 'Registro de extintores'], $h)->assertCreated();
    $this->postJson('/api/v1/aui/notes', ['body' => 'Volver el lunes'], $h)->assertOk();
    // El módulo Auditorías sigue cerrado para esa persona.
    $this->getJson('/api/v1/aui/calendar', $h)->assertForbidden();
});
