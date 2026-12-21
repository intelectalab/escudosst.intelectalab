<?php

use App\Modules\DES\DesController;
use Illuminate\Support\Facades\Route;

// Descansos médicos (detalle clínico) bajo el contrato /medical/... (docs/08 §9 y §18).
Route::middleware(['auth:sanctum', 'company', 'module:DES', 'no.store'])->prefix('medical')->group(function () {
    Route::get('medical-leave-details', [DesController::class, 'listMedical']);
    Route::get('medical-leave-details/{id}', [DesController::class, 'showMedicalDetail'])->whereUuid('id');
    Route::put('medical-leave-details/{id}', [DesController::class, 'saveMedicalByDetail'])->whereUuid('id');
    Route::post('medical-leave-details/{id}/certificate', [DesController::class, 'uploadCertificateByDetail'])->whereUuid('id');
    Route::get('medical-leave-details/{id}/certificate', [DesController::class, 'downloadCertificateByDetail'])->whereUuid('id');
    Route::get('absences/{id}/medical', [DesController::class, 'showMedical'])->whereUuid('id');
    Route::put('absences/{id}/medical', [DesController::class, 'saveMedical'])->whereUuid('id');
    Route::post('absences/{id}/certificate', [DesController::class, 'uploadCertificate'])->whereUuid('id');
    Route::get('absences/{id}/certificate', [DesController::class, 'downloadCertificate'])->whereUuid('id');
});

// Descansos médicos y ausentismo (M-DES SCR-DES-01/03/04): indicadores (base principal) y alias compatibles en /des/...
Route::middleware(['auth:sanctum', 'company', 'module:DES', 'no.store'])->prefix('des')->group(function () {
    Route::get('indicators', [DesController::class, 'indicators']);
    Route::get('absences', [DesController::class, 'absences']);
    Route::post('reauth', [DesController::class, 'reauth'])->middleware('throttle:10,1');
    Route::get('absences/{id}/medical', [DesController::class, 'showMedical'])->whereUuid('id');
    Route::put('absences/{id}/medical', [DesController::class, 'saveMedical'])->whereUuid('id');
    Route::post('absences/{id}/certificate', [DesController::class, 'uploadCertificate'])->whereUuid('id');
    Route::get('absences/{id}/certificate', [DesController::class, 'downloadCertificate'])->whereUuid('id');
});
