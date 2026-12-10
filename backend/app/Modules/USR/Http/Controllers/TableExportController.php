<?php

namespace App\Modules\USR\Http\Controllers;

use App\Core\Support\Xlsx;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Exportar» de las listas de registros: la pantalla manda la lista ya filtrada (con los nombres de columna en español)
 * y aquí se arma un Excel de verdad (.xlsx): título, fecha, fila de títulos en negrita, filtros y panel fijo; cada dato
 * en su columna. La exportación ya quedó en la bitácora al pedir los datos (records con «exporting»).
 *   POST /export/xlsx  { title, columns: [..], rows: [[..], ..] }   (hasta 2 000 filas y 60 columnas)
 */
final class TableExportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'columns' => ['required', 'array', 'min:1', 'max:60'],
            'columns.*' => ['nullable', 'string', 'max:200'],
            'rows' => ['present', 'array', 'max:2000'],
            'rows.*' => ['array', 'max:60'],
            'rows.*.*' => ['nullable', 'string', 'max:5000'],
        ], [
            'rows.max' => 'Se pueden exportar hasta 2 000 filas. Filtra la lista para exportar menos.',
            'columns.max' => 'Se pueden exportar hasta 60 columnas.',
        ]);

        $title = trim($d['title']);
        $rows = [
            [$title],
            ['Exportado el '.now('America/Lima')->format('d/m/Y H:i').' · '.count($d['rows']).' '.(count($d['rows']) === 1 ? 'fila' : 'filas')],
            [],
            array_map(fn ($c) => (string) $c, $d['columns']),
        ];
        foreach ($d['rows'] as $r) {
            // Los números puros van como número (se pueden sumar en Excel); el resto, como texto tal cual se ve en pantalla.
            $rows[] = array_map(fn ($v) => is_string($v) && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $v) ? (str_contains($v, ".") ? (float) $v : (int) $v) : $v, $r);
        }
        // El nombre de la hoja no admite []:*?/\ y tiene como máximo 31 caracteres.
        $sheet = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]+/', ' ', $title)) ?: 'Datos', 0, 31);
        $file = trim(preg_replace('/[^\pL\pN]+/u', '-', $title), '-') ?: 'exportacion';

        return response(Xlsx::build($sheet, $rows, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$file.'.xlsx"',
        ]);
    }
}
