<?php

// Buscador de la cabecera del panel de la plataforma: empresas, consultas de empresas e interesados.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

afterEach(function () {
    DB::connection('pgsql_owner')->delete("delete from support_tickets where subject like 'PRUEBA %'");
});

it('encuentra empresas por nombre o RUC y consultas por código o asunto', function () {
    $t = $this->postJson('/api/v1/me/support-tickets', ['topic' => 'question', 'subject' => 'PRUEBA buscador del panel', 'message' => 'Hola.'], authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))
        ->assertCreated()->json('data');
    app('auth')->forgetGuards();
    $admin = authHeaders(tokenFor(ADMIN_EMAIL));

    $r = $this->getJson('/api/v1/internal/search?q=huaylas', $admin)->assertOk()->json('data');
    expect(collect($r['companies'])->pluck('name')->implode(' '))->toContain('Huaylas');

    $ruc = DB::connection('platform')->selectOne('select ruc from companies where id = ?', [HUAYLAS_ID])->ruc;
    expect(collect($this->getJson('/api/v1/internal/search?q='.substr($ruc, 0, 8), $admin)->json('data.companies'))->pluck('ruc'))->toContain($ruc);

    expect(collect($this->getJson('/api/v1/internal/search?q=buscador del panel', $admin)->json('data.tickets'))->pluck('id'))->toContain($t['id']);
    expect(collect($this->getJson("/api/v1/internal/search?q={$t['code']}", $admin)->json('data.tickets'))->pluck('id'))->toContain($t['id']);

    // Menos de 2 letras: sin resultados. Una empresa no entra.
    expect($this->getJson('/api/v1/internal/search?q=h', $admin)->json('data.companies'))->toBe([]);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/internal/search?q=huaylas', authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertStatus(403);
});
