<?php

// Decisiones de seguridad aprobadas el 23/12 (grupo A):
//  1. Credenciales de voto del comité: solo las ve o reimprime quien organiza la elección (com.elections.update) y cada
//     entrega de enlaces queda en audit_logs («vote_credentials_reprinted», la elección y cuántos enlaces).
//  2. La consultora no devuelve un acceso que quitó la empresa cliente: solo la empresa puede.
//  3. Documentos de contratistas: el consultor verifica (observa o rechaza) y la empresa aprueba (.approve).
//  4. escudo:cuenta-prueba «duenio» y «empresa»: solo correos @example.com y, en producción, con --confirmar.

use Illuminate\Support\Facades\DB;

const DGA_ACCOUNT_ID = '01900000-0000-7000-8000-0000000c0a23';
const DGA_COMPANY_ID = '01900000-0000-7000-8000-0000000c0c23';

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

function dgaUser(string $email): string
{
    return DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
}

/** Membresía de prueba con un rol base (dentro de la transacción de la prueba). */
function dgaMember(string $company, string $email, string $role): void
{
    DB::select("select set_config('app.company_id', ?, false)", [$company]);
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at) select ?, ?, r.id, 'active', now() from roles r where r.account_id is null and r.code = ?",
        [$company, dgaUser($email), $role]);
    DB::select("select set_config('app.company_id', '', false)");
}

function dgaWorker(array $h, string $doc, string $name): string
{
    $id = test()->postJson('/api/v1/records/TRB/workers', ['document_number' => $doc, 'first_name' => $name, 'paternal_last_name' => 'GrupoA'], $h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    DB::update("update workers set hire_on = '2015-01-01', birth_on = '1990-01-01' where id = ?", [$id]);

    return $id;
}

// ── 1. Credenciales de voto ──

it('las credenciales de voto solo las ve quien organiza la elección y cada entrega queda en la bitácora', function () {
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL), AGRO_ID);
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    DB::update("update elections set deleted_at = now() where deleted_at is null and status not in ('results_published', 'cancelled', 'annulled')");
    dgaWorker($h, '72100001', 'Amalia');
    dgaWorker($h, '72100002', 'Bruno');
    $e = $this->postJson('/api/v1/com/elections', ['title' => 'Elección grupo A', 'seats_titular' => 1, 'seats_alternate' => 0], $h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/com/elections/{$e}/open-nominations", [], $h)->assertOk();
    $this->postJson("/api/v1/com/elections/{$e}/credentials", [], $h)->assertCreated();
    $audit = fn () => DB::connection('platform')->select("select actor_user_id, changes->>'count' as n from audit_logs where action = 'vote_credentials_reprinted' and entity_id = ?", [$e]);

    // Quien organiza la elección (Jefe SST) ve los enlaces y queda anotado quién y cuántos.
    $list = $this->getJson("/api/v1/com/elections/{$e}/credentials", $h)->assertOk();
    $delivered = count(array_filter($list->json('data'), fn ($r) => $r['token']));
    expect($delivered)->toBeGreaterThan(0);
    $rows = $audit();
    expect($rows)->toHaveCount(1)->and($rows[0]->actor_user_id)->toBe(dgaUser(ESENCIAL_EMAIL))->and((int) $rows[0]->n)->toBe($delivered);
    // Reimprimir otra vez deja otra fila.
    $this->getJson("/api/v1/com/elections/{$e}/credentials", $h)->assertOk();
    expect($audit())->toHaveCount(2);

    // Quien solo ve la elección (gerencia: com.elections.read) no recibe los enlaces y no se anota nada.
    dgaMember(AGRO_ID, PROFESIONAL_EMAIL, 'management');
    app('auth')->forgetGuards();
    $g = authHeaders(tokenFor(PROFESIONAL_EMAIL), AGRO_ID);
    $this->getJson("/api/v1/com/elections/{$e}/credentials", $g)->assertStatus(403);
    expect($audit())->toHaveCount(2);
});

// ── 2. Consultora y accesos quitados por la empresa cliente ──

describe('consultora', function () {
    beforeEach(function () {
        $o = DB::connection('platform');
        $o->insert("insert into accounts (id, name, account_type) values (?, 'Asesores Grupo A', 'consultancy') on conflict (id) do update set name = excluded.name, account_type = 'consultancy'", [DGA_ACCOUNT_ID]);
        $o->insert("insert into companies (id, account_id, ruc, legal_name) values (?, ?, ?, 'Asesores Grupo A S.A.C.') on conflict (id) do update set deleted_at = null",
            [DGA_COMPANY_ID, DGA_ACCOUNT_ID, rucForTests()]);
        $o->update('update companies set managed_by_account_id = ? where id = ?', [DGA_ACCOUNT_ID, ANDINAS_ID]);
    });

    afterEach(function () {
        DB::rollBack();
        $o = DB::connection('platform');
        $o->update('update companies set managed_by_account_id = null where managed_by_account_id = ?', [DGA_ACCOUNT_ID]);
        $o->update('update companies set deleted_at = now() where id = ?', [DGA_COMPANY_ID]);
    });

    it('la consultora no devuelve un acceso que quitó la empresa cliente; uno que quitó ella misma sí', function () {
        dgaMember(DGA_COMPANY_ID, CORPORATIVO_EMAIL, 'account_admin');
        dgaMember(DGA_COMPANY_ID, ESENCIAL_EMAIL, 'consultant');
        $admin = authHeaders(tokenFor(CORPORATIVO_EMAIL), DGA_COMPANY_ID);
        $esencial = dgaUser(ESENCIAL_EMAIL);
        $assign = fn (bool $on) => $this->postJson('/api/v1/con/assignments', ['company_id' => ANDINAS_ID, 'user_id' => $esencial, 'assigned' => $on], $admin);
        $status = function () use ($esencial) {
            DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
            $s = DB::selectOne('select status from memberships where company_id = ? and user_id = ? and deleted_at is null', [ANDINAS_ID, $esencial])->status;
            DB::select("select set_config('app.company_id', '', false)");

            return $s;
        };

        // La consultora quita y vuelve a dar el acceso: es suyo.
        $assign(true)->assertOk();
        $assign(false)->assertOk();
        expect($status())->toBe('revoked');
        $assign(true)->assertOk();
        expect($status())->toBe('active');

        // La empresa cliente lo suspende (como CompanyUsersController::update: deja updated_by = quien lo hizo).
        DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
        DB::update("update memberships set status = 'suspended', updated_by = ? where company_id = ? and user_id = ?", [dgaUser(PROFESIONAL_EMAIL), ANDINAS_ID, $esencial]);
        DB::select("select set_config('app.company_id', '', false)");
        $assign(false)->assertOk();   // terminar la asignación sigue permitido
        $assign(true)->assertStatus(409)->assertJsonPath('detail', 'La empresa cliente quitó este acceso; solo ella puede devolverlo.');
        expect($status())->toBe('suspended');
    });
});

// ── 3. Documentos de contratistas: el consultor verifica, la empresa aprueba ──

it('el consultor observa documentos de contratistas pero no los aprueba; el Jefe SST sí', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $c = $this->postJson('/api/v1/records/CTR/contractors', ['ruc' => rucForTests(), 'legal_name' => 'Montajes Grupo A SAC', 'risk_level' => 'high'], $h)->assertCreated()->json('data.id');
    $req = $this->postJson('/api/v1/records/CTR/contractor_requirements', ['applies_to' => 'company', 'requirement_code' => 'PGA', 'name' => 'Plan grupo A', 'is_mandatory' => true], $h)
        ->assertCreated()->json('data.id');
    $doc = fn () => $this->postJson('/api/v1/records/CTR/contractor_documents', ['contractor_id' => $c, 'requirement_id' => $req, 'document_kind' => 'plan',
        'expires_on' => now()->addYear()->toDateString()], $h)->assertCreated()->json('data.id');
    $d1 = $doc();
    $d2 = $doc();

    dgaMember(HUAYLAS_ID, ESENCIAL_EMAIL, 'consultant');
    app('auth')->forgetGuards();
    $con = authHeaders(tokenFor(ESENCIAL_EMAIL), HUAYLAS_ID);
    $inbox = $this->getJson('/api/v1/ctr/review', $con)->assertOk();
    expect($inbox->json('can_review'))->toBeTrue()->and($inbox->json('can_approve'))->toBeFalse();
    // Verificar: observar sigue con .verify.
    $this->postJson("/api/v1/ctr/review/{$d1}", ['decision' => 'observe', 'comment' => 'Falta la firma'], $con)->assertOk()->assertJsonPath('data.status', 'observed');
    // Aprobar no: ni desde la bandeja ni por /records.
    $this->postJson("/api/v1/ctr/review/{$d2}", ['decision' => 'approve'], $con)->assertStatus(403);
    $this->patchJson("/api/v1/records/CTR/contractor_documents/{$d2}", ['status' => 'approved'], $con)->assertStatus(403);

    // La empresa (Jefe SST con .approve) aprueba.
    app('auth')->forgetGuards();
    expect($this->getJson('/api/v1/ctr/review', $h)->assertOk()->json('can_approve'))->toBeTrue();
    $this->postJson("/api/v1/ctr/review/{$d2}", ['decision' => 'approve'] + SOLE, $h)->assertOk()->assertJsonPath('data.status', 'approved');
});

// ── 4. Consola de cuentas de prueba ──

it('escudo:cuenta-prueba solo crea cuentas sin verificación en dos pasos con correo @example.com', function () {
    $db = DB::connection('platform');
    $db->beginTransaction();
    try {
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'duenio', 'email' => 'alguien.real@empresa.pe', 'nombre' => 'Persona real'])
            ->expectsOutputToContain('@example.com')->assertExitCode(1);
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'empresa', 'email' => 'admin@empresa.pe', 'nombre' => 'Admin', '--razon' => 'Empresa S.A.C.', '--ruc' => rucForTests()])
            ->expectsOutputToContain('@example.com')->assertExitCode(1);
        expect($db->selectOne("select count(*) as n from users where lower(email) in ('alguien.real@empresa.pe', 'admin@empresa.pe')")->n)->toBe(0);
    } finally {
        $db->rollBack();
    }
});

it('en producción escudo:cuenta-prueba pide --confirmar para crear la cuenta', function () {
    $db = DB::connection('platform');
    $env = app()['env'];
    app()['env'] = 'production';
    $db->beginTransaction();
    try {
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'duenio', 'email' => 'grupo.a@example.com', 'nombre' => 'Dueño de prueba'])
            ->expectsOutputToContain('--confirmar')->assertExitCode(1);
        expect($db->selectOne("select count(*) as n from users where lower(email) = 'grupo.a@example.com'")->n)->toBe(0);
        // Con --confirmar sigue como antes: crea la cuenta y muestra el enlace de contraseña.
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'duenio', 'email' => 'grupo.a@example.com', 'nombre' => 'Dueño de prueba', '--confirmar' => true])
            ->expectsOutputToContain('/restablecer/')->assertExitCode(0);
    } finally {
        $db->rollBack();
        app()['env'] = $env;
    }
});
