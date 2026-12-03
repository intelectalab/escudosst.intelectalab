<?php

// M-SCT: la conciliación guarda la lista de asegurados subida y registra el origen «planilla importada» (§5); la constancia en
// PDF queda como evidencia y desde ella se registra la cobertura a mano con origen «constancia» (SCR-SCT-02); reporte de
// cobertura por periodo y trabajador (§11).

use App\Core\Auth\Permissions;
use App\Modules\SCT\CoverageReportController;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Storage::fake(config('escudo.files_disk', 'local'));
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'SCT' and deleted_at is null", [HUAYLAS_ID]);
    $this->pos = DB::selectOne("insert into positions (company_id, code, name, requires_sctr) values (?, ?, 'Operario SCTR', true) returning id", [HUAYLAS_ID, 'SCS-'.random_int(1000, 999999)])->id;
    $this->pol = DB::selectOne("insert into sctr_policies (company_id, coverage_kind, insurer_type, insurer_name, policy_number, starts_on, ends_on, status)
        values (?, 'health', 'eps', 'EPS Prueba', ?, current_date - 60, current_date + 300, 'active') returning id", [HUAYLAS_ID, 'POL-'.random_int(1000, 999999)])->id;
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->mk = function (string $first): array {
        $dni = (string) random_int(78000000, 78999999);
        $id = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => $first, 'paternal_last_name' => 'Origen', 'current_position_id' => $this->pos], $this->h)
            ->assertCreated()->json('data.id');

        return [$id, $dni];
    };
});

it('guarda la lista subida al conciliar y marca el origen planilla importada', function () {
    [$a, $dni] = ($this->mk)('Planilla');
    $csv = UploadedFile::fake()->createWithContent('asegurados.csv', "documento,nombre\n{$dni},Planilla Origen\n");
    $r = $this->post('/api/v1/sct/reconcile', ['sctr_policy_id' => $this->pol, 'from' => date('Y-m-01'), 'to' => date('Y-m-t'), 'apply' => 1, 'file' => $csv], $this->h + ['Accept' => 'application/json'])
        ->assertOk()->json('data');
    expect($r['created'])->toBe(1)->and($r['file_id'])->not->toBeNull();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $c = DB::selectOne('select source, file_id from sctr_coverages where worker_id = ?', [$a]);
    expect($c->source)->toBe('imported_payroll')->and($c->file_id)->toBe($r['file_id']);
    expect(DB::selectOne('select original_name from files where id = ?', [$r['file_id']])->original_name)->toBe('asegurados.csv');
    // El formulario muestra el origen con su nombre de la ficha.
    $row = $this->getJson("/api/v1/records/SCT/sctr_coverages?f[worker_id]={$a}", $this->h)->json('data.0');
    expect($row['source'])->toBe('imported_payroll');
});

it('guarda la constancia PDF y registra la cobertura a mano con origen constancia, sin duplicar', function () {
    [$a] = ($this->mk)('Constancia');
    [$b] = ($this->mk)('Otro');
    $pdf = fn () => UploadedFile::fake()->createWithContent('constancia.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $body = ['sctr_policy_id' => $this->pol, 'from' => date('Y-m-01'), 'to' => date('Y-m-t'), 'worker_ids' => [$a, $b], 'constancy_number' => 'C-001'];
    $h = $this->h + ['Accept' => 'application/json'];

    $this->post('/api/v1/sct/certificate', $body, $h)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post('/api/v1/sct/certificate', ['file' => UploadedFile::fake()->createWithContent('x.csv', "a,b\n")] + $body, $h)->assertStatus(422);
    $r = $this->post('/api/v1/sct/certificate', ['file' => $pdf()] + $body, $h)->assertCreated()->json('data');
    expect($r['created'])->toBe(2);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $c = DB::selectOne('select source, file_id, constancy_number from sctr_coverages where worker_id = ?', [$a]);
    expect($c->source)->toBe('certificate')->and($c->file_id)->toBe($r['file_id'])->and($c->constancy_number)->toBe('C-001');
    expect($this->post('/api/v1/sct/certificate', ['file' => $pdf()] + $body, $h)->json('data.already'))->toBe(2);
    // RN-SCT-03: fuera de la vigencia de la póliza se rechaza.
    $this->post('/api/v1/sct/certificate', ['file' => $pdf(), 'from' => '2001-01-01', 'to' => '2001-01-31'] + $body, $h)->assertStatus(422)->assertJsonValidationErrors('from');
});

it('reporta la cobertura por periodo y trabajador', function () {
    [$a] = ($this->mk)('Cubierto');
    [$b] = ($this->mk)('Descubierto');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::insert("insert into sctr_coverages (company_id, sctr_policy_id, worker_id, covered_from, covered_until, status, source) values (?, ?, ?, current_date - 40, current_date + 40, 'covered', 'imported_payroll')",
        [HUAYLAS_ID, $this->pol, $a]);
    $from = now()->subDays(10)->toDateString();
    $to = now()->addDays(10)->toDateString();
    $rows = collect(CoverageReportController::rows($from, $to))->keyBy(0);
    $cub = $rows['Cubierto Origen'];
    expect($cub[2])->toBe('Sí')->and($cub[3])->not->toBe('Sin cobertura')->and($cub[6])->toBe('Planilla importada')->and($cub[7])->toBe('Sin cobertura')->and(end($cub))->toBe('No');
    expect($rows['Descubierto Origen'][3])->toBe('Sin cobertura');

    $this->get("/api/v1/sct/coverage-period.xlsx?from={$from}&to={$to}", $this->h)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $this->getJson("/api/v1/sct/coverage-period.xlsx?from={$to}&to={$from}", $this->h)->assertStatus(422);
});
