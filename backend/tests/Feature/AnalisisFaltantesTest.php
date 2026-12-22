<?php

// Análisis externo (puntos que dependían del servidor): acreditar al contratista exige ctr.contractor_accreditations.approve,
// el administrador de contratista solo responde su autoevaluación de homologación (no la valida ni la califica) y un rol sin
// el asistente IA recibe 403 en /iaa/*.

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('HOM', 'CTR') and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    // El flag del asistente se cambia en la conexión de la plataforma (fuera de la transacción de la prueba): se restaura al final.
    $this->iaaFlags = DB::connection('platform')->select("select id, mode, source from feature_flags where company_id = ? and module_code = 'IAA'", [HUAYLAS_ID]);
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'IAA'", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    foreach ($this->iaaFlags as $f) {
        DB::connection('platform')->update('update feature_flags set mode = ?, source = ? where id = ?', [$f->mode, $f->source, $f->id]);
    }
    Permissions::flush();
});

function afxAs(string $email): array
{
    app('auth')->forgetGuards();
    Permissions::flush();
    app()->forgetInstance(CompanyContext::class);

    return authHeaders(tokenFor($email), HUAYLAS_ID);
}

/** Da al usuario una membresía con ese rol base en Huaylas (y, si se indica, el alcance de su contratista). */
function afxMember(string $email, string $role, ?string $contractor = null): void
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
    $rid = DB::selectOne('select id from roles where account_id is null and code = ?', [$role])->id;
    $m = DB::selectOne("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now()) returning id", [HUAYLAS_ID, $uid, $rid])->id;
    if ($contractor) {
        DB::insert("insert into membership_scopes (company_id, membership_id, scope_type, contractor_id) values (?, ?, 'contractor', ?)", [HUAYLAS_ID, $m, $contractor]);
    }
    DB::select("select set_config('app.company_id', '', false)");
}

function afxContractor(string $ruc): string
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $id = DB::selectOne('insert into contractors (company_id, ruc, legal_name) values (?, ?, ?) returning id', [HUAYLAS_ID, $ruc, 'Contratista '.$ruc])->id;
    DB::select("select set_config('app.company_id', '', false)");

    return $id;
}

it('quien solo edita acreditaciones (supervisor SST) no acredita al contratista: exige el permiso de aprobar', function () {
    $ctr = afxContractor('20100070971');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    $acc = DB::selectOne("insert into contractor_accreditations (company_id, contractor_id, service_description, status, created_by) values (?, ?, 'Montaje', 'submitted', ?) returning id",
        [HUAYLAS_ID, $ctr, $uid])->id;
    DB::select("select set_config('app.company_id', '', false)");
    afxMember(PROFESIONAL_EMAIL, 'sst_supervisor');

    $this->patchJson("/api/v1/records/CTR/contractor_accreditations/{$acc}", ['status' => 'accredited'], afxAs(PROFESIONAL_EMAIL))->assertStatus(403);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select status from contractor_accreditations where id = ?', [$acc])->status)->toBe('submitted');
    DB::select("select set_config('app.company_id', '', false)");
});

it('el administrador de contratista responde su autoevaluación, pero no la valida, no la califica ni la vuelve a cambiar', function () {
    $ctr = afxContractor('20100070972');
    afxMember(ESENCIAL_EMAIL, 'contractor_admin', $ctr);
    $h = afxAs(CORPORATIVO_EMAIL);
    $tpl = $this->postJson('/api/v1/records/HOM/vendor_evaluation_templates', ['code' => 'AF-'.random_int(1000, 99999), 'name' => 'Plantilla análisis', 'passing_score' => 70,
        'criteria' => [['name' => 'SST', 'weight' => 60], ['name' => 'Calidad', 'weight' => 40]]], $h)->assertCreated()->json('data.id');
    $ev = $this->postJson('/api/v1/records/HOM/vendor_evaluations', ['template_id' => $tpl, 'vendor_name' => 'Proveedor AF', 'evaluated_on' => now()->toDateString(),
        'contractor_id' => $ctr], $h)->assertCreated()->json('data.id');

    $portal = afxAs(ESENCIAL_EMAIL);
    // «Calificar» es de SST, y la validación («completed») también.
    $this->putJson("/api/v1/hom/evaluations/{$ev}/scores", ['scores' => ['SST' => 5, 'Calidad' => 5]], $portal)->assertStatus(403);
    $this->patchJson("/api/v1/records/HOM/vendor_evaluations/{$ev}", ['status' => 'completed'], $portal)->assertStatus(403);
    // Su autoevaluación sí (portal › homologaciones); enviada, ya no la cambia.
    $this->postJson("/api/v1/ctr/portal/homologations/{$ev}", ['scores' => ['SST' => ['score' => 4], 'Calidad' => ['score' => 3]]], $portal)->assertOk();
    $this->patchJson("/api/v1/records/HOM/vendor_evaluations/{$ev}", ['scores' => ['SST' => ['score' => 5], 'Calidad' => ['score' => 5]]], $portal)->assertStatus(403);

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $row = DB::selectOne('select status, total_score from vendor_evaluations where id = ?', [$ev]);
    DB::select("select set_config('app.company_id', '', false)");
    expect($row->status)->toBe('submitted')->and((float) $row->total_score)->toEqual(72);
});

it('un rol sin el asistente IA recibe 403 en /iaa/* aunque el complemento esté activo', function () {
    afxMember(PROFESIONAL_EMAIL, 'committee_member');
    $this->getJson('/api/v1/iaa/history', afxAs(CORPORATIVO_EMAIL))->assertOk();
    $h = afxAs(PROFESIONAL_EMAIL);
    $this->getJson('/api/v1/iaa/history', $h)->assertStatus(403);
    $this->getJson('/api/v1/iaa/usage', $h)->assertStatus(403);
    $this->postJson('/api/v1/iaa/suggest', ['feature' => 'controls', 'text' => 'Trabajo en altura sobre andamio'], $h)->assertStatus(403);
});
