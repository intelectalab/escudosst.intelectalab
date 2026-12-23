<?php

use App\Modules\LBA\BaselineToolsController;
use App\Modules\LBA\EvidenceReviewController;
use App\Modules\LBA\LoadBaseQuestions;
use Illuminate\Support\Facades\Route;

// Línea base: cargar las preguntas base al diagnóstico (M-LBA). El resto: /records/LBA/...
Route::middleware(['auth:sanctum', 'company', 'module:LBA', 'permission:lba.baseline_items.create'])->prefix('lba')->group(function () {
    Route::post('assessments/{assessment}/load', LoadBaseQuestions::class)->whereUuid('assessment');
});

// Comparativo entre dos diagnósticos y lista de verificación del Anexo 3 en Excel (M-LBA SCR-LBA-05).
Route::middleware(['auth:sanctum', 'company', 'module:LBA'])->prefix('lba')->group(function () {
    Route::get('compare', [BaselineToolsController::class, 'compare']);
    Route::get('assessments/{id}.xlsx', [BaselineToolsController::class, 'xlsx'])->whereUuid('id');
});

// Revisión de los archivos de evidencia del diagnóstico: conforme u observada.
Route::middleware(['auth:sanctum', 'company', 'module:LBA'])->prefix('lba')->group(function () {
    Route::get('assessments/{id}/evidence', [EvidenceReviewController::class, 'index'])->whereUuid('id')->middleware('permission:lba.baseline_items.read');
    Route::post('items/{id}/evidence-review', [EvidenceReviewController::class, 'review'])->whereUuid('id')->middleware('permission:lba.baseline_assessments.approve');
    Route::post('assessments/{id}/decision', [EvidenceReviewController::class, 'decide'])->whereUuid('id')->middleware('permission:lba.baseline_assessments.approve');
});
