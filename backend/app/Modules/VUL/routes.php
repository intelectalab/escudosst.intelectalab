<?php

use App\Modules\VUL\MinorJobsController;
use App\Modules\VUL\ReauthController;
use App\Modules\VUL\VulController;
use Illuminate\Support\Facades\Route;

// Condiciones de vulnerabilidad bajo el contrato /medical/... (docs/08 §9 y §18): solo médico ocupacional con clave médica.
Route::middleware(['auth:sanctum', 'company', 'module:VUL', 'no.store'])->prefix('medical')->group(function () {
    Route::get('vulnerability-records', [VulController::class, 'records']);
    Route::post('vulnerability-records', [VulController::class, 'storeRecord']);
    Route::get('vulnerability-records/{id}', [VulController::class, 'showRecord'])->whereUuid('id');
    Route::put('vulnerability-records/{id}', [VulController::class, 'updateRecord'])->whereUuid('id');
    Route::patch('vulnerability-records/{id}', [VulController::class, 'updateRecord'])->whereUuid('id');
});

// Grupos vulnerables (M-VUL SCR-VUL-01/02/03): adecuaciones (base principal) con su cruce con el IPERC del puesto,
// y alias compatibles en /vul/... El resto: /records/VUL/...
Route::middleware(['auth:sanctum', 'company', 'module:VUL', 'no.store'])->prefix('vul')->group(function () {
    Route::get('adjustments', [VulController::class, 'adjustments']);
    Route::post('adjustments', [VulController::class, 'store']);
    Route::put('adjustments/{id}', [VulController::class, 'update'])->whereUuid('id');
    Route::post('compatibility', [VulController::class, 'compatibility']);
    Route::post('reauth', [VulController::class, 'reauth'])->middleware('throttle:10,1');
    Route::get('records', [VulController::class, 'records']);
    Route::post('records', [VulController::class, 'storeRecord']);
    Route::put('records/{id}', [VulController::class, 'updateRecord'])->whereUuid('id');
    // RN-VUL-03: puestos con trabajos de la lista oficial de trabajos prohibidos para menores (la mantiene la plataforma).
    Route::get('minor-jobs', [MinorJobsController::class, 'index']);
    Route::post('minor-jobs/marks', [MinorJobsController::class, 'store']);
    Route::delete('minor-jobs/marks/{id}', [MinorJobsController::class, 'destroy'])->whereUuid('id');
});

// docs/08 §9: re-autenticación médica en una sola ruta (personal: contraseña + segundo factor + motivo; trabajador: su PIN).
// El token va luego en la cabecera X-Reauth-Token.
Route::middleware(['auth:sanctum', 'company', 'throttle:10,1'])->post('auth/reauth', ReauthController::class);
