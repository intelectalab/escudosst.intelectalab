<?php

// Ethical hacking (BOLA dentro de la empresa): el trabajador solo ve y toca sus propias filas en el motor de registros
// y no opera resultados del aula; un Jefe SST no cambia el acceso de un administrador de cuenta.

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    app('auth')->forgetGuards();
    Permissions::flush();
});

function orAs(string $email, string $role, ?string $workerId = null): array
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
    $rid = DB::selectOne('select id from roles where account_id is null and code = ?', [$role])->id;
    DB::insert("insert into memberships (company_id, user_id, role_id, status, accepted_at, worker_id) values (?, ?, ?, 'active', now(), ?)", [HUAYLAS_ID, $uid, $rid, $workerId]);
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    app()->forgetInstance(CompanyContext::class);

    return authHeaders(tokenFor($email), HUAYLAS_ID);
}

it('el trabajador no ve el padrón ni registros ajenos y no escribe resultados del aula', function () {
    $boss = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $mine = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '61616161', 'first_name' => 'Yo', 'paternal_last_name' => 'Mismo'], $boss)->assertCreated()->json('data.id');
    $other = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '62626262', 'first_name' => 'Otro', 'paternal_last_name' => 'Compañero'], $boss)->assertCreated()->json('data.id');
    $h = orAs(ESENCIAL_EMAIL, 'worker', $mine);

    $list = $this->getJson('/api/v1/records/TRB/workers?per_page=100', $h)->assertOk()->json('data');
    expect(collect($list)->pluck('id')->all())->toBe([$mine]);
    $this->getJson("/api/v1/records/TRB/workers/{$other}", $h)->assertStatus(404);
    $this->getJson("/api/v1/trb/workers/{$other}/app-access", $h)->assertStatus(404);
    $this->postJson('/api/v1/records/AUL/quiz_attempts', ['score' => 20, 'passed' => true], $h)->assertStatus(403);
});

it('un Jefe SST no suspende ni degrada a un administrador de cuenta', function () {
    orAs(PROFESIONAL_EMAIL, 'account_admin');   // un segundo administrador: el último ya está protegido aparte
    $h = orAs(ESENCIAL_EMAIL, 'sst_manager');
    $admin = collect($this->getJson('/api/v1/company/users', authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertOk()->json('data'))
        ->first(fn ($m) => $m['email'] === PROFESIONAL_EMAIL);
    expect($admin)->not->toBeNull();
    $this->patchJson("/api/v1/company/users/{$admin['id']}", ['status' => 'suspended'], $h)->assertStatus(403);
    $this->patchJson("/api/v1/company/users/{$admin['id']}", ['role_code' => 'worker'], $h)->assertStatus(403);
});
