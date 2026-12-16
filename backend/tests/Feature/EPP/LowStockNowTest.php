<?php

// M-EPP RN-EPP-08 / §10: «Stock bajo el mínimo» se avisa al ocurrir, una vez por cruce del mínimo.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

it('avisa al Jefe SST en el momento en que una salida deja el stock bajo el mínimo, sin repetir', function () {
    $h = $this->h;
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'LS-'.random_int(1000, 9999), 'name' => 'Almacén de prueba'], $h)->assertCreated()->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $item = DB::selectOne("insert into ppe_items (company_id, code, name, category, min_stock) values (?, ?, 'Tapones auditivos', 'hearing', 5) returning id", [HUAYLAS_ID, 'LS-'.random_int(1000, 9999)])->id;
    $move = fn (string $type, int $qty) => $this->postJson('/api/v1/records/EPP/ppe_stock_movements',
        ['ppe_item_id' => $item, 'site_id' => $site, 'movement_type' => $type, 'quantity' => $qty, 'moved_at' => now()->toIso8601String(), 'reference' => 'Prueba'], $h)->assertCreated();
    $count = function () use ($item) {
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);

        return (int) DB::selectOne("select count(*) as n from notifications where event_code = 'epp.low_stock' and subject_id = ? and dedupe_key like 'epp.low_stock.now:%'", [$item])->n;
    };

    $move('in', 6);
    $move('out', 1);   // queda 5: en el mínimo, sin aviso
    expect($count())->toBe(0);
    $move('out', 1);   // queda 4: cruza el mínimo → aviso
    $n = $count();
    expect($n)->toBeGreaterThan(0);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select body from notifications where event_code = 'epp.low_stock' and subject_id = ? limit 1", [$item])->body)
        ->toContain('Tapones auditivos')->toContain('quedó en 4')->toContain('mínimo (5)');
    $move('disposal', 1);   // sigue bajo el mínimo: no se repite
    expect($count())->toBe($n);
});
