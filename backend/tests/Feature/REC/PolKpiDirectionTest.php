<?php

// RN-POL-06/07: una meta ligada a un indicador «menor es mejor» es un tope, no un mínimo.

use App\Modules\REC\Rules\DocsFieldRules;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    currentPolicy(HUAYLAS_ID);
    $this->kpi = DB::selectOne("select id from kpi_definitions where code = 'frequency_index' and company_id is null")->id;
    $this->year = (int) now('America/Lima')->year;
});

function kpiDirAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

/** Deja el indicador en ese valor, mide y devuelve la meta. */
function kpiDirMeasure(object $t, float $value, string $target): object
{
    return kpiDirAs(function () use ($t, $value, $target) {
        $day = $t->year.'-01-01';
        DB::update('update kpi_snapshots set value = ? where kpi_definition_id = ?', [$value, $t->kpi])
            || DB::insert("insert into kpi_snapshots (company_id, kpi_definition_id, population, period_start, period_end, value, computed_at) values (?, ?, 'own', ?, ?, ?, now())", [HUAYLAS_ID, $t->kpi, $day, $day, $value]);
        DocsFieldRules::refreshKpiTargets();

        return DB::selectOne('select actual_value::float as v, achievement_pct::float as pct, status from objective_targets where id = ?', [$target]);
    });
}

function kpiDirTarget(object $t, float $limit, array $extra = []): string
{
    $obj = $t->postJson('/api/v1/records/POL/sst_objectives', ['year' => $t->year, 'code' => 'OBJ-IF', 'title' => 'Bajar el índice de frecuencia', 'indicator_kpi_id' => $t->kpi], $t->h)->assertCreated()->json('data.id');

    return $t->postJson('/api/v1/records/POL/objective_targets', ['objective_id' => $obj, 'period_label' => 'Año', 'target_value' => $limit] + $extra, $t->h)->assertCreated()->json('data.id');
}

it('pasarse del tope no es lograr la meta', function () {
    $id = kpiDirTarget($this, 5);
    $r = kpiDirMeasure($this, 10, $id);
    expect($r->pct)->toEqual(50)->and($r->status)->toBe('at_risk');
    expect(kpiDirMeasure($this, 6, $id)->status)->toBe('on_track');   // 83 %: sobre el umbral ámbar (70)
});

it('dentro del tope va en camino, y vuelve a rojo si el indicador sube', function () {
    $id = kpiDirTarget($this, 5);
    $r = kpiDirMeasure($this, 4, $id);
    expect($r->pct)->toEqual(100)->and($r->status)->toBe('on_track');
    expect(kpiDirMeasure($this, 12, $id)->status)->toBe('at_risk');
});

it('queda lograda cuando termina el periodo dentro del tope', function () {
    $this->travelTo(now('America/Lima')->setDate($this->year, 6, 15));
    $id = kpiDirTarget($this, 5, ['target_on' => $this->year.'-01-31']);
    expect(kpiDirMeasure($this, 4, $id)->status)->toBe('achieved');
});

it('corrige una meta de este año que se marcó como lograda por error', function () {
    $id = kpiDirTarget($this, 5);
    kpiDirAs(fn () => DB::update("update objective_targets set status = 'achieved', achievement_pct = 200 where id = ?", [$id]));
    expect(kpiDirMeasure($this, 10, $id)->status)->toBe('at_risk');
});

it('acepta una meta de cero accidentes', function () {
    $id = kpiDirTarget($this, 0);
    expect(kpiDirMeasure($this, 0, $id)->status)->toBe('on_track')
        ->and(kpiDirMeasure($this, 2, $id)->status)->toBe('at_risk');
});
