<?php

namespace App\Modules\INS\Http;

use App\Core\Auth\Scope;
use App\Http\Controllers\Controller;
use App\Modules\INS\Services\InspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ejecución de inspecciones (M-INS), con empresa activa:
 *
 *  GET  /ins/inspections/{id}/checklist   ítems de la plantilla con sus respuestas y hallazgos
 *  POST /ins/inspections/{id}/answers     guardar respuestas {answers: [{item_id, answer, comment}]}
 *  POST /ins/inspections/{id}/finish      finalizar: puntaje y hallazgos {summary}
 *  POST /ins/findings/{id}/action         acción correctiva desde un hallazgo {title, responsible_user_id, due_on}
 */
class InspectionController extends Controller
{
    public function __construct(private InspectionService $service) {}

    public function checklist(string $inspection): JsonResponse
    {
        Scope::assertRow('inspections', $inspection);

        return response()->json(['data' => $this->service->checklist($inspection)]);
    }

    public function answers(Request $request, string $inspection): JsonResponse
    {
        Scope::assertRowWritable('inspections', $inspection);
        $answers = $request->input('answers');
        $data = $this->service->answer($inspection, is_array($answers) ? $answers : []);
        $this->service->place($inspection, $request->input('location'));

        return response()->json(['data' => $data]);
    }

    public function finish(Request $request, string $inspection): JsonResponse
    {
        Scope::assertRowWritable('inspections', $inspection);
        // SCR-INS-03: ubicación GPS del equipo al ejecutar la inspección (si el navegador la da).
        $this->service->place($inspection, $request->input('location'));

        return response()->json(['data' => $this->service->finish($inspection, $request->input('summary'))]);
    }

    public function action(Request $request, string $finding): JsonResponse
    {
        Scope::assertRow('findings', $finding);

        return response()->json(['data' => $this->service->actionFromFinding($finding, $request->all())], 201);
    }
}
