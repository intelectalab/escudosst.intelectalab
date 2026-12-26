<?php

// Fase 4 (ESC-DSH-03, ESC-DSH-04, ESC-DSH-T02 a T04, ESC-POL-04): catálogo de indicadores, propios y contratistas por separado,
// cálculos nuevos y objetivos enlazados al valor guardado del que salió su avance.

use App\Core\Tenancy\DbContext;
use App\Modules\DSH\Services\KpiCatalog;
use App\Modules\DSH\Services\KpiService;
use App\Modules\DSH\Services\KpiSnapshots;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\DocsFieldRules;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'KPC-S', 'name' => 'Sede catálogo'], $this->h)->assertCreated()->json('data.id');
});

function kpcAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $r = $fn();
    DB::select("select set_config('app.company_id', '', false)");

    return $r;
}

/** El caso de la ficha: 120 000 horas propias, 40 000 de contratistas y un accidente incapacitante de un contratista. */
function kpcAcceptance(object $t, bool $contractorHours = true): string
{
    return kpcAs(function () use ($t, $contractorHours) {
        $c = DB::selectOne("insert into contractors (company_id, ruc, legal_name, status) values (?, ?, 'Contratista catálogo', 'active') returning id", [HUAYLAS_ID, rucForTests()])->id;
        DB::insert('insert into man_hours (company_id, period_year, period_month, site_id, worker_count, hours_worked, contractor_worker_count, contractor_hours) values (?, 2025, 3, ?, 50, 120000, 20, ?)',
            [HUAYLAS_ID, $t->site, $contractorHours ? 40000 : 0]);
        DB::insert("insert into sst_events (company_id, code, event_type, occurred_at, site_id, description, lost_days, is_contractor_event, contractor_id, status)
                    values (?, 'KPC-1', 'disabling_accident', '2025-03-10 10:00:00-05', ?, 'Accidente del contratista', 4, true, ?, 'registered')", [HUAYLAS_ID, $t->site, $c]);

        return $c;
    });
}

function kpcValue(string $code, array $opts = []): array
{
    return kpcAs(fn () => (new KpiService)->forPopulation($opts['population'] ?? null, $opts['contractor'] ?? null)
        ->overview($opts['year'] ?? (int) date('Y'), $opts['site'] ?? null, null, [$code])[0]);
}

it('separa el índice de propios, contratistas y toda la fuerza laboral con sus propias horas', function () {
    $c = kpcAcceptance($this);
    $k = collect($this->getJson("/api/v1/dsh/population?year=2025&site_id={$this->site}", $this->h)->assertOk()->json('data.items'))->firstWhere('code', 'frequency_index');
    expect((float) $k['own']['value'])->toBe(0.0)->and((float) $k['own']['denominator'])->toBe(120000.0)
        ->and((float) $k['contractor']['value'])->toBe(25.0)->and((float) $k['contractor']['denominator'])->toBe(40000.0)
        ->and((float) $k['all']['value'])->toBe(6.25)->and((float) $k['all']['denominator'])->toBe(160000.0);

    // Por contratista: los accidentes sí se separan; el índice dice qué dato falta en vez de usar las horas de todos.
    $list = $this->getJson("/api/v1/dsh/population/contractors?year=2025&site_id={$this->site}&code=disabling_accidents_count", $this->h)->assertOk()->json('data.items');
    expect(collect($list)->firstWhere('id', $c)['value'])->toBe(1);
    $fi = $this->getJson("/api/v1/dsh/population/contractors?year=2025&site_id={$this->site}&code=frequency_index", $this->h)->assertOk()->json('data.items');
    $one = collect($fi)->firstWhere('id', $c);
    expect($one['value'])->toBeNull()->and($one['label'])->toBe('No aplica')->and($one['basis'])->toContain('horas-hombre');
    $this->getJson('/api/v1/dsh/population/contractors?code=legal_compliance', $this->h)->assertStatus(400);
});

it('sin horas de contratistas no calcula con la base equivocada', function () {
    kpcAcceptance($this, false);
    foreach (['contractor', 'all'] as $p) {
        $k = kpcValue('frequency_index', ['year' => 2025, 'site' => $this->site, 'population' => $p]);
        expect($k['value'])->toBeNull()->and($k['label'])->toBe('No aplica')->and($k['basis'])->toContain('horas-hombre');
    }
    expect(kpcValue('frequency_index', ['year' => 2025, 'site' => $this->site, 'population' => 'own'])['value'])->toBe(0.0);
});

it('el filtro de población del tablero recalcula lo que la distingue y marca lo que no', function () {
    kpcAcceptance($this);
    $k = collect($this->getJson("/api/v1/dsh/overview?year=2025&site_id={$this->site}&population=contractor", $this->h)->assertOk()->json('data.kpis'))->keyBy('code');
    expect((float) $k['frequency_index']['value'])->toBe(25.0)->and($k['frequency_index']['by_population'])->toBeTrue()->and($k['legal_compliance']['by_population'])->toBeFalse();
    $this->getJson('/api/v1/dsh/overview?population=otra', $this->h)->assertStatus(400);
});

it('el tablero principal sigue con los de siempre y «todos» agrega los demás, sin los que aún no se calculan', function () {
    $main = array_column($this->getJson('/api/v1/dsh/overview', $this->h)->assertOk()->json('data.kpis'), 'code');
    $all = array_column($this->getJson('/api/v1/dsh/overview?set=all', $this->h)->assertOk()->json('data.kpis'), 'code');
    expect($main)->toContain('frequency_index')->not->toContain('iperc_coverage')
        ->and($all)->toContain('frequency_index', 'iperc_coverage', 'budget_execution')->not->toContain('psychosocial_high_risk_plan', 'surveillance_coverage');
});

it('cada fórmula del catálogo corre en todos sus ámbitos y su enlace existe', function () {
    kpcAs(function () {
        $area = DB::selectOne('insert into areas (company_id, site_id, code, name) values (?, ?, \'KPC-A\', \'Área catálogo\') returning id', [HUAYLAS_ID, $this->site])->id;
        $calc = new ReflectionMethod(KpiService::class, 'compute');
        foreach ([[null, []], [$this->site, []], [null, [$area]]] as [$site, $areas]) {
            foreach ([null, 'own', 'contractor', 'all'] as $p) {
                $svc = (new KpiService)->forAreas($areas)->forPopulation($p);
                $svc->overview((int) date('Y'), $site, null, []);
                foreach (KpiCatalog::keys() as $key) {
                    if (KpiCatalog::pending($key) === null && (! $p || KpiCatalog::byPopulation($key))) {
                        expect($calc->invoke($svc, $key))->toHaveKeys(['value', 'numerator', 'denominator', 'label', 'basis']);
                    }
                }
            }
        }
    });
    $res = Registry::data()['resources'];
    foreach (KpiCatalog::keys() as $key) {
        [$module, $table] = KpiCatalog::records($key);
        if ($table) {
            expect($res[$table]['module'] ?? null)->toBe($module, $key);
        }
    }
    // Todo indicador global tiene su fórmula descrita en el catálogo.
    foreach (DB::connection('platform')->select('select formula_key from kpi_definitions where company_id is null and deleted_at is null') as $d) {
        expect(KpiCatalog::formula($d->formula_key))->not->toBeNull();
    }
});

it('calcula los obligatorios sobre sus registros', function () {
    kpcAs(function () {
        $p = fn (string $n) => DB::selectOne("insert into positions (company_id, code, name, is_critical, status) values (?, ?, ?, true, 'active') returning id", [HUAYLAS_ID, 'KPC-'.$n, 'Puesto '.$n])->id;
        $this->p1 = $p('1');
        $p('2');
    });
    $before = kpcValue('iperc_coverage');
    kpcAs(function () {
        $crit = DB::selectOne("select id from risk_criteria where is_default and company_id is null limit 1")->id;
        $m = DB::selectOne("insert into iperc_matrices (company_id, code, title, position_id, risk_criteria_id, status) values (?, 'KPC-M', 'Matriz', ?, ?, 'active') returning id", [HUAYLAS_ID, $this->p1, $crit])->id;
        $v = DB::selectOne("insert into iperc_versions (company_id, iperc_matrix_id, version_number, status, criteria_snapshot) values (?, ?, 1, 'draft', '{}') returning id", [HUAYLAS_ID, $m])->id;
        DB::insert("insert into iperc_rows (company_id, iperc_version_id, row_number, process, activity, task, hazard, risk, probability_value, severity_value, risk_level)
                    values (?, ?, 1, 'P', 'A', 'T', 'Altura', 'Caída', 10, 3, 'intolerable')", [HUAYLAS_ID, $v]);
        DB::update('update iperc_matrices set current_version_id = ? where id = ?', [$v, $m]);
    });
    $after = kpcValue('iperc_coverage');
    expect($after['numerator'])->toBe($before['numerator'] + 1)->and($after['denominator'])->toBe($before['denominator'])
        ->and(kpcValue('iperc_critical_uncontrolled')['value'])->toBeGreaterThanOrEqual(1);

    // Enfermedades ocupacionales: sobre los expuestos declarados; sin ellos, «No aplica».
    kpcAs(fn () => DB::insert("insert into sst_events (company_id, code, event_type, occurred_at, site_id, description, status) values (?, 'KPC-E', 'occupational_disease', now(), ?, 'Hipoacusia', 'registered')", [HUAYLAS_ID, $this->site]));
    $k = kpcValue('incidence_rate_diseases', ['site' => $this->site]);
    expect($k['value'])->toBeNull()->and($k['basis'])->toContain('expuestos');
});

it('la empresa cambia sus umbrales o desactiva un indicador sin tocar el catálogo ni la historia', function () {
    $global = fn () => DB::connection('platform')->selectOne("select green_threshold, is_active from kpi_definitions where company_id is null and code = 'iperc_coverage'");
    $items = collect($this->getJson('/api/v1/dsh/catalog', $this->h)->assertOk()->json('data.items'))->keyBy('code');
    expect($items['iperc_coverage']['state'])->toBe('active')->and($items['iperc_coverage']['formula'])->not->toBeNull()
        ->and($items['psychosocial_high_risk_plan']['state'])->toBe('pending')->and($items['psychosocial_high_risk_plan']['reason'])->toContain('plan de intervención')
        ->and($items['frequency_index']['by_population'])->toBeTrue();

    $this->putJson('/api/v1/dsh/catalog/iperc_coverage', ['green' => 80, 'amber' => 90, 'is_active' => true], $this->h)->assertStatus(422);
    $this->putJson('/api/v1/dsh/catalog/iperc_coverage', ['green' => 95, 'amber' => 60, 'is_active' => true], $this->h)->assertOk();
    expect($global()->green_threshold)->toBeNull();

    // Lo que se enlaza apunta al indicador del catálogo, no a la copia de la empresa, que puede retirarse.
    $globalId = DB::connection('platform')->selectOne("select id from kpi_definitions where company_id is null and code = 'iperc_coverage'")->id;
    expect(kpcAs(fn () => collect(KpiService::available())->firstWhere('code', 'iperc_coverage')->id))->toBe($globalId);

    app(KpiSnapshots::class)->reprocess(HUAYLAS_ID, (int) date('Y', strtotime('-1 month')), (int) date('n', strtotime('first day of last month')), 'Prueba de la historia', (string) DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id);
    $n = fn () => kpcAs(fn () => (int) DB::selectOne("select count(*) as n from kpi_snapshots s join kpi_definitions k on k.id = s.kpi_definition_id where k.code = 'iperc_coverage' and k.company_id is null")->n);
    expect($n())->toBeGreaterThan(0);

    $this->putJson('/api/v1/dsh/catalog/iperc_coverage', ['green' => 95, 'amber' => 60, 'is_active' => false], $this->h)->assertOk();
    expect($global()->is_active)->toBeTrue()->and($n())->toBeGreaterThan(0)
        ->and(array_column($this->getJson('/api/v1/dsh/overview?set=all', $this->h)->json('data.kpis'), 'code'))->not->toContain('iperc_coverage')
        ->and(array_column($this->getJson('/api/v1/dsh/boards', $this->h)->json('data.kpis'), 'code'))->not->toContain('iperc_coverage');

    // De vuelta al catálogo: se quita la copia de la empresa.
    $this->putJson('/api/v1/dsh/catalog/iperc_coverage', ['green' => null, 'amber' => null, 'is_active' => true], $this->h)->assertOk();
    expect(kpcAs(fn () => DB::selectOne("select 1 as ok from kpi_definitions where company_id is not null and code = 'iperc_coverage' and deleted_at is null")))->toBeNull();

    $this->postJson('/api/v1/dsh/catalog', ['name' => 'IPERC de mis puestos', 'base_code' => 'iperc_coverage', 'green' => 100, 'amber' => 50], $this->h)->assertCreated();
    $this->postJson('/api/v1/dsh/catalog', ['name' => 'Foro', 'base_code' => 'psychosocial_high_risk_plan'], $this->h)->assertStatus(422);
});

it('con un parámetro por definir dice cuál falta y no calcula', function () {
    kpcAcceptance($this);
    companyParamForTests(HUAYLAS_ID, 'frequency_index_factor', 'por_definir');
    $k = collect($this->getJson("/api/v1/dsh/overview?year=2025&site_id={$this->site}", $this->h)->assertOk()->json('data.kpis'))->firstWhere('code', 'frequency_index');
    expect($k['value'])->toBeNull()->and($k['missing_parameter'])->toBe('frequency_index_factor')->and($k['basis'])->toContain('Parámetros pendientes');
    expect(collect($this->getJson('/api/v1/dsh/catalog', $this->h)->json('data.items'))->firstWhere('code', 'frequency_index')['state'])->toBe('missing_parameter');
});

it('guarda cada valor con su población y el objetivo dice de cuál salió', function () {
    currentPolicy(HUAYLAS_ID);
    $year = (int) date('Y');
    $kpi = DB::connection('platform')->selectOne("select id from kpi_definitions where company_id is null and code = 'registers_up_to_date'")->id;
    $this->postJson('/api/v1/records/POL/sst_objectives', ['year' => $year, 'code' => 'OBJ-KPC0', 'title' => 'Sin forma de medir'], $this->h)->assertStatus(422)->assertJsonValidationErrors('indicator');
    $obj = $this->postJson('/api/v1/records/POL/sst_objectives', ['year' => $year, 'code' => 'OBJ-KPC', 'title' => 'Registros al día', 'indicator_kpi_id' => $kpi], $this->h)->assertCreated()->json('data.id');
    $snap = kpcAs(function () use ($kpi, $year) {
        DB::delete('update kpi_snapshots set deleted_at = now() where kpi_definition_id = ?', [$kpi]);

        return DB::selectOne("insert into kpi_snapshots (company_id, kpi_definition_id, period_start, period_end, value) values (?, ?, ?, ?, 40) returning id", [HUAYLAS_ID, $kpi, "{$year}-01-01", "{$year}-01-31"])->id;
    });
    $target = $this->postJson('/api/v1/records/POL/objective_targets', ['objective_id' => $obj, 'period_label' => (string) $year, 'target_value' => 80, 'unit' => '%'], $this->h)->assertCreated()->json('data.id');
    $row = fn () => kpcAs(fn () => DB::selectOne('select actual_value, kpi_snapshot_id, achievement_pct from objective_targets where id = ?', [$target]));
    expect((float) $row()->actual_value)->toBe(40.0)->and($row()->kpi_snapshot_id)->toBe($snap)->and((float) $row()->achievement_pct)->toBe(50.0);

    // Al guardar un valor más nuevo, la meta lo toma y recuerda cuál es; los umbrales del indicador no cambian.
    $new = kpcAs(fn () => DB::selectOne("insert into kpi_snapshots (company_id, kpi_definition_id, period_start, period_end, value) values (?, ?, ?, ?, 60) returning id", [HUAYLAS_ID, $kpi, "{$year}-02-01", "{$year}-02-28"])->id);
    kpcAs(fn () => DocsFieldRules::refreshKpiTargets());
    expect((float) $row()->actual_value)->toBe(60.0)->and($row()->kpi_snapshot_id)->toBe($new);
    $this->getJson("/api/v1/pol/objectives/{$obj}/sources", $this->h)->assertOk()->assertJsonPath('data.0.value', 60)->assertJsonPath('data.0.period_end', "{$year}-02-28");

    // La meta del año que se ve junto al indicador es la del objetivo (RN-DSH-11).
    kpcAs(fn () => DB::update("update sst_objectives set status = 'active' where id = ?", [$obj]));
    expect(collect($this->getJson('/api/v1/dsh/catalog', $this->h)->json('data.items'))->firstWhere('code', 'registers_up_to_date')['goal']['value'])->toEqual(80);

    // Solo «contratistas» puede nombrar a uno (RN-DSH-09).
    expect(fn () => DB::transaction(fn () => kpcAs(fn () => DB::insert("insert into kpi_snapshots (company_id, kpi_definition_id, period_start, period_end, population, contractor_id) values (?, ?, '2024-01-01', '2024-01-31', 'own', ?)",
        [HUAYLAS_ID, $kpi, kpcAcceptance($this)]))))->toThrow(Illuminate\Database\QueryException::class);
});
