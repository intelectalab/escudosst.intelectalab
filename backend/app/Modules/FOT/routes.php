<?php

use App\Modules\FOT\CredentialCheckController;
use Illuminate\Support\Facades\Route;

// Fotocheck (M-FOT): indicadores y revisión de requisitos de un trabajador antes de emitir. El resto: /records/FOT/...
Route::middleware(['auth:sanctum', 'company', 'module:FOT', 'permission:fot.credentials.read'])->prefix('fot')->group(function () {
    Route::get('summary', [CredentialCheckController::class, 'summary']);
    Route::get('evaluate', [CredentialCheckController::class, 'evaluate']);
});

// Requisitos por puesto, verificación en campo con historial e impresión por lote (M-FOT SCR-FOT-01/03/04/07).
Route::middleware(['auth:sanctum', 'company', 'module:FOT'])->prefix('fot')->group(function () {
    Route::get('matrix', [\App\Modules\FOT\FotToolsController::class, 'matrix']);
    Route::get('credentials/batch', [\App\Modules\FOT\FotToolsController::class, 'batch']);
    Route::get('credentials/{id}/verifications', [\App\Modules\FOT\FotToolsController::class, 'history'])->whereUuid('id');
    Route::post('credentials/{id}/verifications', [\App\Modules\FOT\FotToolsController::class, 'verify'])->whereUuid('id')->middleware('throttle:60,1');
    // RN-FOT-08: rotación del token del QR.
    Route::post('credentials/{id}/rotate-token', [\App\Modules\FOT\FotToolsController::class, 'rotate'])->whereUuid('id')->middleware('throttle:10,1');
    // M-FOT §11: estado de habilitación por área y tipo; historial de verificaciones por trabajador y punto de acceso.
    Route::get('reports/enablement', [\App\Modules\FOT\FotReportsController::class, 'enablement']);
    Route::get('reports/enablement.xlsx', [\App\Modules\FOT\FotReportsController::class, 'enablementXlsx']);
    Route::get('reports/verifications.xlsx', [\App\Modules\FOT\FotReportsController::class, 'verifications']);
});
