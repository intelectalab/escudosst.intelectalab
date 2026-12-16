<?php

// M-DSH §8 y RN-DSH-06: el mes en curso queda «provisional» y se actualiza cada día; el mes terminado queda «closed» y no se
// recalcula salvo reproceso explícito con motivo, que queda en la bitácora. Un año terminado se muestra con sus valores cerrados.

use App\Modules\DSH\Services\KpiSnapshots;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function ssAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function ssRow(string $start): ?object
{
    return ssAs(fn () => DB::selectOne("select s.id, s.value, s.status, s.period_end::text as period_end, s.reprocessed_at, s.reprocess_reason, k.code
        from kpi_snapshots s join kpi_definitions k on k.id = s.kpi_definition_id
       where s.period_start = ? and s.site_id is null and s.area_id is null and s.deleted_at is null order by k.code limit 1", [$start]));
}

it('el mes en curso es provisional, el terminado se cierra y ya no se recalcula solo', function () {
    $year = (int) date('Y');
    $jan = "{$year}-01-01";
    $now = date('Y-m-01');
    app(KpiSnapshots::class)->forCompany(HUAYLAS_ID);
    expect(ssRow($now)->status)->toBe('provisional');
    if ($jan === $now) {
        $this->markTestSkipped('En enero no hay un mes terminado del año.');
    }
    $row = ssRow($jan);
    expect($row->status)->toBe('closed')->and($row->period_end)->toBe("{$year}-01-31");

    // Un valor cerrado no cambia con la corrida diaria.
    ssAs(fn () => DB::update('update kpi_snapshots set value = 987.654 where id = ?', [$row->id]));
    app(KpiSnapshots::class)->forCompany(HUAYLAS_ID);
    expect((float) ssRow($jan)->value)->toBe(987.654);

    // Un mes terminado que quedó provisional (el cálculo no llegó al último día) se completa al último día y se cierra.
    ssAs(fn () => DB::update("update kpi_snapshots set status = 'provisional', closed_at = null, period_end = ? where period_start = ?", ["{$year}-01-20", $jan]));
    app(KpiSnapshots::class)->forCompany(HUAYLAS_ID);
    $row = ssRow($jan);
    expect($row->status)->toBe('closed')->and($row->period_end)->toBe("{$year}-01-31")->and((float) $row->value)->not->toBe(987.654);

    $h = collect($this->getJson('/api/v1/dsh/history', $this->h)->assertOk()->json('data.series'))->first();
    expect(collect($h['points'])->firstWhere('month', 1)['status'])->toBe('closed')
        ->and(collect($h['points'])->firstWhere('month', (int) date('n'))['status'])->toBe('provisional');
});

it('reprocesa un mes cerrado solo con motivo, lo deja en la bitácora y no acepta el mes en curso', function () {
    $year = (int) date('Y');
    if (date('n') === '1') {
        $this->markTestSkipped('En enero no hay un mes terminado del año.');
    }
    $jan = "{$year}-01-01";
    app(KpiSnapshots::class)->forCompany(HUAYLAS_ID);
    $row = ssRow($jan);
    ssAs(fn () => DB::update('update kpi_snapshots set value = 987.654 where id = ?', [$row->id]));

    expect($this->getJson('/api/v1/dsh/history', $this->h)->json('data.can_reprocess'))->toBeTrue();
    $this->postJson('/api/v1/dsh/history/reprocess', ['year' => $year, 'month' => 1], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.reason.0', 'Escribe el motivo del recálculo.');
    $this->postJson('/api/v1/dsh/history/reprocess', ['year' => $year, 'month' => (int) date('n'), 'reason' => 'Se corrigió un registro del mes'], $this->h)
        ->assertStatus(422)->assertJsonPath('errors.month.0', 'Ese mes aún no termina: se actualiza solo cada día.');

    $this->postJson('/api/v1/dsh/history/reprocess', ['year' => $year, 'month' => 1, 'reason' => 'Se corrigió un registro de enero'], $this->h)->assertOk();
    $row = ssRow($jan);
    expect($row->status)->toBe('closed')->and((float) $row->value)->not->toBe(987.654)
        ->and($row->reprocessed_at)->not->toBeNull()->and($row->reprocess_reason)->toBe('Se corrigió un registro de enero');
    $log = ssAs(fn () => DB::selectOne("select reason, changes from audit_logs where action = 'kpi_month_reprocessed' and company_id = ? order by created_at desc limit 1", [HUAYLAS_ID]));
    expect($log->reason)->toBe('Se corrigió un registro de enero')
        ->and(json_decode($log->changes, true)['before'][$row->code])->toEqual(987.654);
});

it('un año terminado se muestra con los valores cerrados de diciembre', function () {
    $last = (int) date('Y') - 1;
    $def = DB::selectOne("select id, code from kpi_definitions where company_id is null and deleted_at is null and is_active and code = 'inspection_compliance'");
    ssAs(fn () => DB::insert("insert into kpi_snapshots (company_id, kpi_definition_id, period_start, period_end, value, numerator, denominator, status_color, details, status, closed_at)
        values (?, ?, ?, ?, 77.5, 31, 40, 'amber', ?::jsonb, 'closed', now())",
        [HUAYLAS_ID, $def->id, "{$last}-12-01", "{$last}-12-31", json_encode(['label' => '77,5 %', 'basis' => '31 de 40 inspecciones (cierre del año).'])]));

    $r = $this->getJson("/api/v1/dsh/overview?year={$last}", $this->h)->assertOk()->json('data');
    $k = collect($r['kpis'])->firstWhere('code', 'inspection_compliance');
    expect($r['period_status'])->toBe('closed')->and($k['value'])->toEqual(77.5)->and($k['label'])->toBe('77,5 %')->and($k['color'])->toBe('amber');
    expect($this->getJson('/api/v1/dsh/overview', $this->h)->json('data.period_status'))->toBe('provisional');
});
