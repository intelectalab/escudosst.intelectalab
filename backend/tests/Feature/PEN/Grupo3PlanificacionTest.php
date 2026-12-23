<?php

// Pendientes de código, grupo 3 (planificación y riesgos): plan anual sin duplicar el año aprobado, nueva versión del programa de
// capacitación, comité instalado antes de activarse, último resultado del requisito legal, condiciones de la revisión del cambio
// registradas después, política que pasa sola a vigente, meta con unidad para activar el objetivo y control del IPERC rechazado.

use App\Core\Auth\Permissions;
use App\Modules\NOT\SstAlerts;
use App\Modules\REC\Rules\ImprovementRules;
use App\Modules\REC\Rules\ProgramRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
});

afterEach(function () {
    app('auth')->forgetGuards();
    Permissions::flush();
    DB::select("select set_config('app.company_id', '', false)");
});

function pen3As(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $out = $fn();
    DB::select("select set_config('app.company_id', '', false)");

    return $out;
}

it('con un plan anual aprobado del año no se crea otro desde cero', function () {
    $year = 2041;
    pen3As(fn () => DB::insert("insert into annual_plans (company_id, year, title, status, version_number) values (?, ?, 'Plan 2041', 'approved', 1)", [HUAYLAS_ID, $year]));
    $this->postJson('/api/v1/records/PLA/annual_plans', ['title' => 'Otro plan 2041', 'year' => $year], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.year.0', fn ($m) => str_contains($m, 'Nueva versión'));
});

it('el programa de capacitación aprobado se cambia con una nueva versión y al aprobarse la anterior se cierra', function () {
    $year = 2042;
    $old = pen3As(fn () => DB::selectOne("insert into training_programs (company_id, year, title, status) values (?, ?, 'Programa 2042', 'approved') returning id", [HUAYLAS_ID, $year])->id);
    pen3As(fn () => DB::insert("insert into training_program_items (company_id, training_program_id, topic, training_type, is_mandatory_legal, legal_basis, planned_month, status)
                                 values (?, ?, 'Uso de EPP', 'specific', true, 'Ley 29783 art. 35', 3, 'planned')", [HUAYLAS_ID, $old]));
    $this->postJson('/api/v1/records/PCA/training_programs', ['year' => $year, 'title' => 'Duplicado'], $this->h)->assertStatus(422)->assertJsonValidationErrors('year');
    $new = $this->postJson("/api/v1/pca/programs/{$old}/new-version", [], $this->h)->assertCreated()->assertJsonPath('data.version_number', 2)->json('data.id');
    $this->postJson("/api/v1/pca/programs/{$old}/new-version", [], $this->h)->assertStatus(409);
    $item = pen3As(fn () => DB::selectOne('select topic, legal_basis from training_program_items where training_program_id = ?', [$new]));
    expect($item->topic)->toBe('Uso de EPP')->and($item->legal_basis)->toBe('Ley 29783 art. 35');
    // La aprobación de la nueva (con sus requisitos) se prueba en ProgramsTest; aquí el cierre de la anterior.
    pen3As(fn () => app(ProgramRules::class)->after('update', ['table' => 'training_programs'], $new, ['status' => 'approved'], (object) ['status' => 'committee_review']));
    expect(pen3As(fn () => DB::selectOne('select status from training_programs where id = ?', [$old])->status))->toBe('closed');
});

it('el comité se instala antes de activarse y vence solo al terminar su mandato', function () {
    $c = pen3As(fn () => DB::selectOne("insert into committees (company_id, committee_type, name, status, period_start_on, period_end_on) values (?, 'supervisor', 'Supervisor G3', 'forming', '2023-01-01', '2027-12-31') returning id", [HUAYLAS_ID])->id);
    $this->patchJson("/api/v1/records/COM/committees/{$c}", ['status' => 'active'], $this->h)->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'instalarse'));
    $this->patchJson("/api/v1/records/COM/committees/{$c}", ['status' => 'installed'], $this->h)->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'Supervisor SST'));
    pen3As(fn () => DB::update("update committees set status = 'installed', period_end_on = '2025-01-01' where id = ?", [$c]));
    pen3As(fn () => app(SstAlerts::class)->refreshStatuses(DB::connection()));
    expect(pen3As(fn () => DB::selectOne('select status from committees where id = ?', [$c])->status))->toBe('expired');
});

it('la matriz legal guarda el último resultado de cada requisito', function () {
    $norm = collect($this->getJson('/api/v1/records/MRL/legal_requirements/options/legal_norm_id?q=29783', $this->h)->json('data'))->first()['id'];
    $req = $this->postJson('/api/v1/records/MRL/legal_requirements', ['legal_norm_id' => $norm, 'article' => 'Art. 60', 'requirement' => 'Entregar EPP', 'responsible_user_id' => $this->me], $this->h)
        ->assertCreated()->json('data.id');
    // «Cumple» se demuestra con un archivo o un registro del sistema.
    $eval = ['legal_requirement_id' => $req, 'result' => 'compliant', 'evidence_notes' => 'Se cumple', 'evaluated_on' => now()->toDateString()];
    $this->postJson('/api/v1/records/MRL/requirement_evaluations', $eval, $this->h)->assertStatus(422)->assertJsonValidationErrors('evidence_file_id');
    $file = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->image('cargo.jpg'), 'module' => 'MRL'], $this->h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/MRL/requirement_evaluations', $eval + ['evidence_file_id' => $file], $this->h)->assertCreated();
    $this->getJson("/api/v1/records/MRL/legal_requirements/{$req}", $this->h)->assertJsonPath('data.last_result', 'compliant');
    $this->getJson('/api/v1/mrl/catalog?status=repealed', $this->h)->assertOk();
});

it('las condiciones que el revisor registra después se vuelven acciones', function () {
    // MOC es un complemento: la regla se prueba directo (la edición por la API la cubre ImprovementTest cuando está contratado).
    $c = pen3As(fn () => DB::selectOne("insert into change_requests (company_id, code, title, change_type, description, status, requested_by) values (?, ?, 'Cambio de turno G3', 'process', 'Turno noche', 'under_review', ?) returning id",
        [HUAYLAS_ID, 'MOC-G3-'.substr(uniqid(), -5), $this->me])->id);
    $r = pen3As(fn () => DB::selectOne("insert into change_reviews (company_id, change_request_id, reviewer_user_id, review_area, is_required, decision, conditions, reviewed_at)
                                         values (?, ?, ?, 'sst', true, 'approve_with_conditions', 'Iluminación de 300 lux en el pasillo', now()) returning id", [HUAYLAS_ID, $c, $this->me])->id);
    pen3As(fn () => app(ImprovementRules::class)->after('update', ['table' => 'change_reviews'], $r, ['decision' => 'approve_with_conditions'], (object) ['decision' => null]));
    pen3As(fn () => app(ImprovementRules::class)->after('update', ['table' => 'change_reviews'], $r, ['decision' => 'approve_with_conditions'], (object) ['decision' => null]));
    expect(pen3As(fn () => DB::selectOne("select count(*) n from corrective_actions where source_type = 'change' and source_id = ? and deleted_at is null", [$c])->n))->toBe(1);
});

it('la política aprobada pasa sola a vigente en su fecha', function () {
    $p = pen3As(fn () => DB::selectOne("insert into sst_policies (company_id, version_number, title, status, effective_on, approved_at) values (?, 99, 'Política G3', 'approved', current_date, now()) returning id", [HUAYLAS_ID])->id);
    pen3As(fn () => app(SstAlerts::class)->refreshStatuses(DB::connection()));
    expect(pen3As(fn () => DB::selectOne('select status from sst_policies where id = ?', [$p])->status))->toBe('current');
});
