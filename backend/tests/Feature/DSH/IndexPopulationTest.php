<?php

// RN-EST-07 y RN-ACC-09: los índices usan accidentes y horas-hombre de la misma población, y el tablero da lo mismo que Estadísticas.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->year = 2025;
    $this->site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'IDX-S', 'name' => 'Sede índices'], $this->h)->assertCreated()->json('data.id');
    indexPopAs(function () {
        $contractor = DB::selectOne("insert into contractors (company_id, ruc, legal_name) values (?, '20100070970', 'Contratista índices') returning id", [HUAYLAS_ID])->id;
        DB::insert('insert into man_hours (company_id, period_year, period_month, site_id, worker_count, hours_worked, contractor_worker_count, contractor_hours) values (?, ?, 3, ?, 50, 10000, 200, 40000)',
            [HUAYLAS_ID, $this->year, $this->site]);
        foreach ([['IDX-1', null, 5], ['IDX-2', $contractor, 20]] as [$code, $ctr, $days]) {
            DB::insert("insert into sst_events (company_id, code, event_type, occurred_at, site_id, description, lost_days, is_contractor_event, contractor_id, status)
                        values (?, ?, 'disabling_accident', ?, ?, 'Prueba de índices', ?, ?, ?, 'registered')",
                [HUAYLAS_ID, $code, "{$this->year}-03-10 10:00:00-05", $this->site, $days, $ctr ? 'true' : 'false', $ctr]);
        }
    });
});

function indexPopAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

/** Los dos números que deben coincidir: tablero y «Calcular mes». */
function indexPopBoth(object $t): array
{
    $k = collect($t->getJson("/api/v1/dsh/overview?year={$t->year}&site_id={$t->site}", $t->h)->assertOk()->json('data.kpis'));
    $m = collect($t->postJson('/api/v1/est/months', ['year' => $t->year, 'month' => 3], $t->h)->assertOk()->json('data'))->firstWhere('site_id', $t->site);

    return [
        [(float) $k->firstWhere('code', 'frequency_index')['value'], (float) $k->firstWhere('code', 'severity_index')['value']],
        [(float) $m['frequency_index'], (float) $m['severity_index']],
    ];
}

it('sin contratistas cuenta solo accidentes y horas del personal propio', function () {
    [$dash, $est] = indexPopBoth($this);
    // 1 accidente y 5 días sobre 10 000 h (antes: 2 accidentes y 25 días sobre 10 000 h).
    expect($dash)->toBe([100.0, 500.0])->and($est)->toBe($dash);
});

it('con contratistas suma sus accidentes y también sus horas', function () {
    indexPopAs(fn () => DB::insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from) values (?, 'include_contractors_in_stats', 'true', 'boolean', 'Prueba', '2020-01-01')", [HUAYLAS_ID]));
    [$dash, $est] = indexPopBoth($this);
    // 2 accidentes y 25 días sobre 50 000 h.
    expect($dash)->toBe([40.0, 500.0])->and($est)->toBe($dash);
});

it('Estadísticas marca el evento de contratista que no entra en los índices', function () {
    $r = $this->getJson("/api/v1/est/months/{$this->year}/3/reconcile", $this->h)->assertOk()->json('data');
    $e = collect($r['events'])->keyBy('code');
    expect($r['includes_contractors'])->toBeFalse()->and($e['IDX-1']['contractor'])->toBeFalse()->and($e['IDX-2']['contractor'])->toBeTrue();
});
