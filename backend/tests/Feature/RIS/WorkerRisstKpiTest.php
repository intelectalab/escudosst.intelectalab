<?php

// M-RIS SCR-RIS-04: el RISST vigente en la app del trabajador (contenido para el índice navegable y su entrega) y «Recibí el
// RISST» firma la entrega con la misma evidencia de firma. §12: KPI «% RISST entregado» en el tablero, sin meta por defecto.

use App\Modules\DSH\Services\KpiService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function risAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function risVersion(): string
{
    return risAs(function () {
        DB::update("update risst_versions set status = 'obsolete' where status = 'effective'");
        $n = (int) DB::selectOne('select coalesce(max(version_number), 0) + 1 as n from risst_versions')->n;

        return DB::selectOne("insert into risst_versions (company_id, version_number, title, status, effective_on, content_html, content_outline)
                               values (?, ?, 'Reglamento interno', 'effective', current_date, ?, ?::jsonb) returning id",
            [HUAYLAS_ID, $n, '<h2>Disposiciones generales</h2><p>Objetivos</p><h2>Preparación ante emergencias</h2><p>Brigadas</p>', json_encode(['emergencies'])])->id;
    });
}

it('muestra el RISST vigente al trabajador y «Recibí el RISST» firma su entrega', function () {
    $ver = risVersion();
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '77447744', 'first_name' => 'Rita', 'paternal_last_name' => 'Risst'], $this->h)->assertCreated()->json('data.id');
    $code = $this->postJson("/api/v1/trb/workers/{$w}/app-access", [], $this->h)->assertCreated()->json('data.code');
    app('auth')->forgetGuards();
    $s = $this->postJson('/api/v1/auth/worker/activate', ['dni' => '77447744', 'code' => $code, 'pin' => '736251', 'pin_confirmation' => '736251', 'device_uid' => 'wdev-'.uniqid()])
        ->assertCreated()->json();
    $wh = authHeaders($s['token'], HUAYLAS_ID);
    $del = risAs(fn () => DB::selectOne('select id from risst_deliveries where risst_version_id = ? and worker_id = ? and deleted_at is null', [$ver, $w])?->id
        ?? DB::selectOne("insert into risst_deliveries (company_id, risst_version_id, worker_id, status) values (?, ?, ?, 'pending') returning id", [HUAYLAS_ID, $ver, $w])->id);

    $r = $this->getJson('/api/v1/me/worker/risst', $wh)->assertOk()->json('data');
    expect($r['version_id'])->toBe($ver)->and($r['content_html'])->toContain('Preparación ante emergencias')
        ->and($r['sections'])->toBe(['emergencies'])->and($r['delivery']['id'])->toBe($del)->and($r['delivery']['signed'])->toBeFalse();

    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'risst', 'id' => $del, 'pin' => '736251', 'read_confirmed' => true], $wh)->assertOk()->assertJsonPath('data.status', 'signed');
    $d = risAs(fn () => DB::selectOne('select status, method, signature_id from risst_deliveries where id = ?', [$del]));
    expect($d->status)->toBe('delivered')->and($d->method)->toBe('app_signature')->and($d->signature_id)->not->toBeNull();
    expect($this->getJson('/api/v1/me/worker/risst', $wh)->json('data.delivery.signed'))->toBeTrue();
});

it('calcula el KPI «% RISST entregado» con las entregas firmadas de la versión vigente, sin color por defecto', function () {
    $ver = risVersion();
    $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '77447745', 'first_name' => 'Raúl', 'paternal_last_name' => 'Kpi'], $this->h)->assertCreated();
    [$active, $signed] = risAs(function () use ($ver) {
        $active = (int) DB::selectOne("select count(*) as n from workers where deleted_at is null and status = 'active'")->n;
        $w = DB::selectOne("select id from workers where deleted_at is null and status = 'active' limit 1")->id;
        DB::update("update risst_deliveries set status = 'delivered', method = 'physical_signed' where risst_version_id = ? and worker_id = ?", [$ver, $w]);
        if (! DB::selectOne('select 1 as ok from risst_deliveries where risst_version_id = ? and worker_id = ?', [$ver, $w])) {
            DB::insert("insert into risst_deliveries (company_id, risst_version_id, worker_id, status, method) values (?, ?, ?, 'delivered', 'physical_signed')", [HUAYLAS_ID, $ver, $w]);
        }

        return [$active, (int) DB::selectOne("select count(distinct worker_id) as n from risst_deliveries d join workers w on w.id = d.worker_id and w.status = 'active' and w.deleted_at is null
                                               where d.risst_version_id = ? and d.status = 'delivered' and d.deleted_at is null", [$ver])->n];
    });
    $k = risAs(fn () => collect(app(KpiService::class)->overview((int) date('Y'), null))->firstWhere('code', 'risst_delivered'));
    expect($k)->not->toBeNull()->and($k['numerator'])->toBe($signed)->and($k['denominator'])->toBe($active)->and($k['color'])->toBeNull();
    // Con la meta que fija la empresa (umbrales propios del indicador), se colorea.
    risAs(fn () => DB::insert("insert into kpi_definitions (company_id, code, name, module_code, formula_key, unit, direction, green_threshold, amber_threshold, granularity, is_active)
                                values (?, 'risst_delivered', '% RISST entregado', 'RIS', 'risst_delivered_pct', '%', 'higher_better', 100, 99.9, 'monthly', true)", [HUAYLAS_ID]));
    $k2 = risAs(fn () => collect(app(KpiService::class)->overview((int) date('Y'), null))->firstWhere('code', 'risst_delivered'));
    expect($k2['color'])->not->toBeNull();
});
