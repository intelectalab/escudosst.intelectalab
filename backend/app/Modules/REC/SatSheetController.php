<?php

namespace App\Modules\REC;

use App\Core\Contracts\PdfRenderer;
use App\Core\Tenancy\CompanyContext;
use App\Modules\REC\Sat\SatSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * M-ACC ESC-ACC-05: ficha de notificación al MTPE en el orden de los formularios del D.S. 006-2022-TR.
 *  GET /acc/events/{id}/sat-sheet?person=      ficha con los datos resueltos y la lista de los que faltan
 *  PUT /acc/events/{id}/sat-sheet              completa lo que el sistema no tiene
 *  GET /acc/events/{id}/sat-sheet.pdf?person=  la misma ficha para imprimir
 * Ambas salen de la versión del formulario que corresponde al evento y de los datos de ese momento.
 * La ve y la llena quien registra la notificación (trae el documento y el domicilio de la persona).
 */
class SatSheetController extends FieldReportsController
{
    private function sheet(string $id, ?string $person): SatSheet
    {
        $this->can('acc.sst_events.read');
        $this->can('acc.event_notifications.update');

        return new SatSheet($this->row('sst_events', $id, 'El evento no existe o es de otra empresa.'), $person);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['person' => ['nullable', 'uuid']]);

        return response()->json(['data' => $this->sheet($id, $d['person'] ?? null)->toArray()]);
    }

    public function save(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['person' => ['nullable', 'uuid'], 'values' => ['required', 'array', 'max:120']], ['values.required' => 'No hay nada que guardar.']);
        $sheet = $this->sheet($id, $d['person'] ?? null);
        $changed = $sheet->save($d['values'], (string) auth()->id());
        if ($changed !== []) {
            $ctx = app(CompanyContext::class);
            // En la bitácora queda qué campos cambiaron, no su contenido (son datos personales).
            DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
                        values (?, ?, ?, 'user', 'sat_sheet_saved', 'ACC', 'sst_events', ?, ?::jsonb, ?::inet, ?)",
                [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $id, json_encode(['person' => $sheet->person?->id, 'fields' => $changed], JSON_UNESCAPED_UNICODE),
                    $request->ip(), mb_substr((string) $request->userAgent(), 0, 300)]);
        }

        return $this->show($request, $id);
    }

    public function pdf(Request $request, string $id): Response
    {
        $d = $request->validate(['person' => ['nullable', 'uuid']]);
        $sheet = $this->sheet($id, $d['person'] ?? null)->toArray();
        $html = view('reports.sat_sheet', ['s' => $sheet, 'company' => $this->company(), 'generatedAt' => now('America/Lima')->format('d/m/Y H:i')])->render();

        return response(app(PdfRenderer::class)->render($html, ['paper' => 'A4']), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'inline; filename="ficha-mtpe-'.preg_replace('/[^A-Za-z0-9-]/', '', (string) $sheet['event']['code']).'.pdf"']);
    }
}
