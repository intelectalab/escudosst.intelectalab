<?php

// Catálogos de referencia que las fichas no traen y que carga el Dueño de la plataforma: ubigeo del INEI (SCR-TEN-03),
// lista oficial de trabajos prohibidos para menores (RN-VUL-03) y columnas obligatorias de los registros (RN-REG-02).
// Las escrituras de la plataforma van por su conexión (fuera de la transacción de la prueba): se limpian al final.

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('VUL', 'REG') and deleted_at is null", [HUAYLAS_ID]);
    app('auth')->forgetGuards();
    \App\Core\Auth\Permissions::flush();
});

it('el Dueño carga el ubigeo del INEI y la sede solo acepta un código del catálogo', function () {
    $p = DB::connection('platform');
    expect((int) $p->selectOne('select count(*) as n from ubigeo_districts')->n)->toBe(0);
    $admin = authHeaders(tokenFor(ADMIN_EMAIL));
    $csv = "Instituto Nacional de Estadística\n\nUbigeo;Departamento;Provincia;Distrito\n10101;Amazonas;Chachapoyas;Chachapoyas\n150101;Lima;Lima;Lima\n150141;Lima;Lima;Surquillo\nxx;;;\n";
    $file = UploadedFile::fake()->createWithContent('ubigeo_inei.csv', $csv);
    try {
        $this->post('/api/v1/internal/catalogs/reference/ubigeo', ['file' => $file], $admin + ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.loaded', 3)->assertJsonPath('data.skipped', 1);
        expect($p->selectOne("select department from ubigeo_districts where code = '010101'")->department)->toBe('Amazonas');
        expect(collect($this->getJson('/api/v1/internal/catalogs/reference/ubigeo?q=surqui', $admin)->assertOk()->json('data'))->pluck('code')->all())->toBe(['150141']);
        expect((int) $p->selectOne("select count(*) as n from audit_logs where action = 'ubigeo_catalog_imported' and created_at > now() - interval '1 minute'")->n)->toBeGreaterThan(0);

        $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
        expect($this->getJson('/api/v1/ten/ubigeo?code=1501', $h)->assertOk()->json('data'))->toHaveCount(2);
        $this->postJson('/api/v1/records/TEN/sites', ['code' => 'UBI-1', 'name' => 'Sede ubigeo', 'ubigeo' => '999999'], $h)->assertStatus(422)->assertJsonValidationErrors('ubigeo');
        $this->postJson('/api/v1/records/TEN/sites', ['code' => 'UBI-2', 'name' => 'Sede Surquillo', 'ubigeo' => '150141'], $h)->assertCreated();
    } finally {
        $p->delete('delete from ubigeo_districts');
    }
});

it('solo el Dueño carga el ubigeo', function () {
    $file = UploadedFile::fake()->createWithContent('u.csv', "Ubigeo;Departamento;Provincia;Distrito\n150101;Lima;Lima;Lima\n");
    $this->post('/api/v1/internal/catalogs/reference/ubigeo', ['file' => $file], authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID) + ['Accept' => 'application/json'])
        ->assertForbidden();
});

it('la empresa marca en el puesto un trabajo de la lista oficial y el menor ya no se asigna a ese puesto', function () {
    $p = DB::connection('platform');
    $admin = authHeaders(tokenFor(ADMIN_EMAIL));
    $job = $this->postJson('/api/v1/internal/catalogs/reference/minor-jobs', ['description' => 'Trabajos en altura de prueba', 'legal_reference' => 'Lista a confirmar'], $admin)
        ->assertCreated()->json('data.id');
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $position = DB::selectOne("insert into positions (company_id, code, name) values (?, 'MEN-01', 'Operario de altura') returning id", [HUAYLAS_ID])->id;
    try {
        expect($p->selectOne('select to_confirm from minor_prohibited_jobs where id = ?', [$job])->to_confirm)->toBeTrue();
        $list = $this->getJson('/api/v1/vul/minor-jobs', $h)->assertOk()->json('data');
        expect(collect($list['jobs'])->pluck('id'))->toContain($job)->and($list['can_edit'])->toBeTrue();

        $mark = $this->postJson('/api/v1/vul/minor-jobs/marks', ['position_id' => $position, 'job_id' => $job], $h)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/vul/minor-jobs/marks', ['position_id' => $position, 'job_id' => $job], $h)->assertStatus(422)->assertJsonValidationErrors('job_id');
        expect(DB::selectOne("select count(*) as n from audit_logs where action = 'minor_job_marked' and entity_id = ?", [$mark])->n)->toBe(1);

        app()->instance(\App\Core\Tenancy\CompanyContext::class, new \App\Core\Tenancy\CompanyContext(HUAYLAS_ID, '', 'sst_manager', 'Huaylas', '20000000000'));
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
        expect(collect(\App\Modules\VUL\MinorGuard::conflicts($position))->where('family', 'minor_job')->pluck('task')->all())->toBe(['Trabajos en altura de prueba']);
        expect(fn () => \App\Modules\VUL\MinorGuard::assertAllowed(now()->subYears(16)->toDateString(), $position, 'position_id'))
            ->toThrow(\App\Core\Http\ApiProblem::class);
        \App\Modules\VUL\MinorGuard::assertAllowed(now()->subYears(30)->toDateString(), $position, 'position_id');
        app()->forgetInstance(\App\Core\Tenancy\CompanyContext::class);

        // El Dueño la desactiva: deja de contar.
        $this->patchJson("/api/v1/internal/catalogs/reference/minor-jobs/{$job}", ['is_active' => false], authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk();
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
        expect(collect(\App\Modules\VUL\MinorGuard::conflicts($position))->where('family', 'minor_job')->all())->toBe([]);

        $this->deleteJson("/api/v1/vul/minor-jobs/marks/{$mark}", [], authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertSuccessful();
        $this->postJson('/api/v1/internal/catalogs/reference/minor-jobs', ['description' => 'Trabajo no autorizado'], authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertForbidden();
    } finally {
        DB::update('update position_minor_prohibitions set deleted_at = now() where job_id = ?', [$job]);
        // La marca (en la transacción de la prueba) retiene la fila del trabajo hasta el final: se da de baja sin borrarla.
        $p->update('update minor_prohibited_jobs set deleted_at = now(), is_active = false where id = ?', [$job]);
    }
});

it('el Dueño fija las columnas obligatorias de un registro y la validación previa marca las filas que las tienen vacías', function () {
    $admin = authHeaders(tokenFor(ADMIN_EMAIL));
    $summary = $this->getJson('/api/v1/internal/catalogs/reference', $admin)->assertOk()->json('data');
    expect($summary['reg']['required'])->toBe([])->and($summary['reg']['columns'])->toHaveKey('accidents');

    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    // Una revisión de un equipo de emergencia sin comentarios: la columna «Comentarios» queda vacía en el registro.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $site = DB::selectOne('select id from sites where company_id = ? order by is_main desc limit 1', [HUAYLAS_ID])->id;
    $eq = DB::selectOne("insert into emergency_equipment (company_id, code, equipment_type, site_id) values (?, 'EXT-REG-1', 'fire_extinguisher', ?) returning id", [HUAYLAS_ID, $site])->id;
    DB::insert("insert into equipment_checks (company_id, equipment_id, check_type, checked_at, result) values (?, ?, 'monthly_inspection', now(), 'ok')", [HUAYLAS_ID, $eq]);
    [$type, $col] = ['emergency_equipment', 'Comentarios'];
    expect($summary['reg']['columns'][$type])->toContain($col);
    expect($this->getJson("/api/v1/reg/{$type}/check", $h)->assertOk()->json('data.missing'))->toBe([]);

    $admin = authHeaders(tokenFor(ADMIN_EMAIL));
    $p = DB::connection('platform');
    $old = $p->selectOne("select id from legal_parameters where company_id is null and key = 'reg_required_columns' and deleted_at is null and valid_to is null");
    try {
        $this->putJson('/api/v1/internal/catalogs/reference/reg-columns', ['columns' => [$type => ['No existe']], 'reason' => 'Validado por el especialista'], $admin)->assertStatus(422);
        $this->putJson('/api/v1/internal/catalogs/reference/reg-columns', ['columns' => [$type => [$col]]], $admin)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->putJson('/api/v1/internal/catalogs/reference/reg-columns', ['columns' => [$type => [$col]], 'reason' => 'Validado por el especialista'], $admin)
            ->assertOk()->assertJsonPath("data.required.{$type}", [$col]);
        expect($p->selectOne("select to_confirm from legal_parameters where company_id is null and key = 'reg_required_columns' and deleted_at is null and valid_to is null")->to_confirm)->toBeTrue();
        \Illuminate\Support\Facades\Cache::flush();

        $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
        $missing = $this->getJson("/api/v1/reg/{$type}/check", $h)->assertOk()->json('data.missing');
        expect(collect($missing)->firstWhere('code', 'EXT-REG-1'))->toMatchArray(['missing' => [$col], 'link' => '/m/eqe']);
        $this->putJson('/api/v1/internal/catalogs/reference/reg-columns', ['columns' => [], 'reason' => 'Validado por el especialista'], $h)->assertForbidden();
    } finally {
        $p->delete("delete from legal_parameters where company_id is null and key = 'reg_required_columns' and id <> ?", [$old->id]);
        $p->update('update legal_parameters set valid_to = null where id = ?', [$old->id]);
        \Illuminate\Support\Facades\Cache::flush();
    }
});
