<?php

// «Exportar a Excel» de las listas: el servidor arma un .xlsx con cada dato en su columna.

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('arma un Excel con el título, los encabezados y cada dato en su columna', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $res = $this->postJson('/api/v1/export/xlsx', [
        'title' => 'Programas',
        'columns' => ['Año', 'Título', 'Estado', 'Avance (%)'],
        'rows' => [['2026', 'Programa Anual de SST 2026 (PASST)', 'En ejecución', '59.17'], ['2025', 'Programa Anual de SST 2025 (PASST)', 'Cerrado', '66.67']],
    ], $h)->assertOk();
    expect($res->headers->get('Content-Type'))->toContain('spreadsheetml')
        ->and($res->headers->get('Content-Disposition'))->toContain('Programas.xlsx');

    $file = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($file, $res->getContent());
    $zip = new ZipArchive;
    expect($zip->open($file))->toBeTrue();
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($file);
    // Encabezados estilizados en la fila 4, título y subtítulo combinados, anchos automáticos y avance como número.
    expect($sheet)->toContain('<c r="A4" t="inlineStr" s="3"><is><t xml:space="preserve">Año</t>')
        ->toContain('<c r="D4" t="inlineStr" s="3"><is><t xml:space="preserve">Avance (%)</t>')
        ->toContain('<t xml:space="preserve">En ejecución</t>')
        ->toContain('<c r="D5" s="6"><v>59.17</v></c>')
        ->toContain('<mergeCell ref="A1:D1"/>');
});

it('rechaza más de 2 000 filas y pide sesión con empresa', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $this->postJson('/api/v1/export/xlsx', ['title' => 'X', 'columns' => ['A'], 'rows' => array_fill(0, 2001, ['1'])], $h)
        ->assertStatus(422)->assertJsonPath('errors.rows.0', 'Se pueden exportar hasta 2 000 filas. Filtra la lista para exportar menos.');
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/export/xlsx', ['title' => 'X', 'columns' => ['A'], 'rows' => []])->assertStatus(401);
});
