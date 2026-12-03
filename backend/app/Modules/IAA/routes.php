<?php

use App\Modules\IAA\AssistantController;
use Illuminate\Support\Facades\Route;

// Asistente IA (complemento): responde con la biblioteca que entrena el equipo de EscudoSST (sin IA de pago).
Route::middleware(['auth:sanctum', 'company', 'module:IAA', 'throttle:20,1'])->post('iaa/suggest', [AssistantController::class, 'suggest']);

// IPERC sugerido e investigación guiada: propuestas pendientes que una persona acepta (al borrador / al árbol) o descarta.
Route::middleware(['auth:sanctum', 'company', 'module:IAA'])->prefix('iaa')->group(function () {
    Route::post('iperc/suggest', [\App\Modules\IAA\GuidedController::class, 'iperc'])->middleware('throttle:20,1');
    Route::post('investigation/guide', [\App\Modules\IAA\GuidedController::class, 'investigation'])->middleware('throttle:20,1');
    Route::post('suggestions/{id}/accept', [\App\Modules\IAA\GuidedController::class, 'accept'])->whereUuid('id');
    Route::post('suggestions/{id}/reject', [\App\Modules\IAA\GuidedController::class, 'reject'])->whereUuid('id');
    Route::get('history', [\App\Modules\IAA\GuidedController::class, 'history']);
    Route::post('document/read', [\App\Modules\IAA\IaaExtrasController::class, 'readDocument'])->middleware('throttle:10,1');
    Route::post('courses/suggest', [\App\Modules\IAA\IaaExtrasController::class, 'courses'])->middleware('throttle:10,1');
    // M-IAA §12: sugerencias aplicables en ATS (pasos con peligros y controles) y RIS (secciones del art. 74 del borrador).
    Route::post('ats/suggest', [\App\Modules\IAA\IaaApplyController::class, 'ats'])->middleware('throttle:20,1');
    Route::post('risst/outline', [\App\Modules\IAA\IaaApplyController::class, 'risst'])->middleware('throttle:10,1');
    Route::get('usage', [\App\Modules\IAA\GuidedController::class, 'usage']);
    Route::get('requests/{id}/suggestions', [\App\Modules\IAA\GuidedController::class, 'suggestions'])->whereUuid('id');
    // IA-04: borrador de acta del comité (docs/17 §1); y el estado de una solicitud que fue a la cola (§2, 202 «en proceso»).
    Route::post('minutes/draft', [\App\Modules\IAA\MinutesController::class, 'draft'])->middleware(['throttle:10,1', 'permission:com.committee_meetings.update']);
    Route::get('requests/{id}', [\App\Modules\IAA\GuidedController::class, 'requestStatus'])->whereUuid('id');
});

// Panel › Asistente IA: el equipo entrena al asistente (temas, palabras clave, preguntas sin respuesta).
Route::middleware(['auth:sanctum', 'platform'])->prefix('internal/assistant')->group(function () {
    Route::get('/', [\App\Modules\IAA\KnowledgeController::class, 'index']);
    Route::post('topics', [\App\Modules\IAA\KnowledgeController::class, 'store']);
    Route::put('topics/{id}', [\App\Modules\IAA\KnowledgeController::class, 'update'])->whereUuid('id');
    Route::delete('topics/{id}', [\App\Modules\IAA\KnowledgeController::class, 'destroy'])->whereUuid('id');
    Route::post('misses/{id}', [\App\Modules\IAA\KnowledgeController::class, 'miss'])->whereUuid('id');
    Route::post('try', [\App\Modules\IAA\KnowledgeController::class, 'try']);
});
