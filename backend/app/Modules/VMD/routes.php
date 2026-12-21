<?php

use App\Modules\VMD\VmdController;
use Illuminate\Support\Facades\Route;

// Vigilancia médica bajo el contrato /medical/... (docs/08 §9 y §18): base médica separada, clave médica y no-store.
Route::middleware(['auth:sanctum', 'company', 'module:VMD', 'no.store'])->prefix('medical')->group(function () {
    Route::get('surveillance-programs', [VmdController::class, 'programs']);
    Route::post('surveillance-programs', [VmdController::class, 'createProgram']);
    Route::patch('surveillance-programs/{id}', [VmdController::class, 'updateProgram'])->whereUuid('id');
    Route::get('surveillance-programs/{id}/exposed', [VmdController::class, 'programExposed'])->whereUuid('id');
    Route::get('surveillance-cases', [VmdController::class, 'cases']);
    Route::post('surveillance-cases', [VmdController::class, 'createCase']);
    Route::get('surveillance-cases/{id}', [VmdController::class, 'showCase'])->whereUuid('id');
    Route::patch('surveillance-cases/{id}', [VmdController::class, 'updateCase'])->whereUuid('id');
    Route::get('surveillance-cases/{id}/clinical-notes', [VmdController::class, 'listNotes'])->whereUuid('id');
    Route::post('surveillance-cases/{id}/clinical-notes', [VmdController::class, 'addNote'])->whereUuid('id');
    Route::get('clinical-notes', [VmdController::class, 'clinicalNotes']);
});

// Vigilancia médica (M-VMD): alias compatibles en /vmd/... e indicadores agregados sin nombres.
Route::middleware(['auth:sanctum', 'company', 'module:VMD', 'no.store'])->prefix('vmd')->group(function () {
    Route::post('reauth', [VmdController::class, 'reauth'])->middleware('throttle:10,1');
    Route::get('programs', [VmdController::class, 'programs']);
    Route::get('indicators', [VmdController::class, 'indicators']);
    // §11: informe agregado (sin nombres) para el comité y la revisión por la dirección.
    Route::get('report', [VmdController::class, 'report']);
    Route::get('report.xlsx', [VmdController::class, 'reportXlsx']);
    Route::get('exposures', [VmdController::class, 'exposures']);
    Route::get('programs/{id}/exposed', [VmdController::class, 'programExposed'])->whereUuid('id');
    Route::post('programs', [VmdController::class, 'createProgram']);
    Route::patch('programs/{id}', [VmdController::class, 'updateProgram'])->whereUuid('id');
    Route::get('cases', [VmdController::class, 'cases']);
    Route::post('cases', [VmdController::class, 'createCase']);
    Route::get('cases/{id}', [VmdController::class, 'showCase'])->whereUuid('id');
    Route::patch('cases/{id}', [VmdController::class, 'updateCase'])->whereUuid('id');
    Route::post('cases/{id}/notes', [VmdController::class, 'addNote'])->whereUuid('id');
});
