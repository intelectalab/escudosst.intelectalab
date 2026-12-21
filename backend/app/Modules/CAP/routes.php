<?php

use App\Modules\CAP\CapToolsController;
use App\Modules\CAP\CertificatesController;
use App\Modules\CAP\MatrixController;
use App\Modules\CAP\MatrixImportController;
use App\Modules\CAP\PrintController;
use App\Modules\CAP\ProgramOverviewController;
use App\Modules\CAP\ProgramTopicsController;
use App\Modules\CAP\ProgramVersionController;
use Illuminate\Support\Facades\Route;

// Emisión de certificados de una capacitación (M-CAP RN-CAP-03, 07). El resto: /records/CAP/...
Route::middleware(['auth:sanctum', 'company', 'module:CAP', 'permission:cap.trainings.read'])->prefix('cap')->group(function () {
    Route::get('matrix', MatrixController::class);
    Route::get('compliance', [MatrixController::class, 'compliance']);
    // SCR-CAP-07: matriz por cargo desde Excel (plantilla, revisión y guardado).
    Route::get('matrix/template.xlsx', [MatrixImportController::class, 'template']);
    Route::post('matrix/import', [MatrixImportController::class, 'import']);
    // SCR-CAP-07: propuesta de la matriz desde el IPERC y el PCA (se revisa y se aceptan las elegidas).
    Route::get('matrix/proposals', [MatrixImportController::class, 'proposals']);
    Route::post('matrix/proposals', [MatrixImportController::class, 'acceptProposals']);
    Route::post('sessions/{id}/invite', [MatrixController::class, 'invite'])->whereUuid('id');
    Route::post('certificates/validate', [CertificatesController::class, 'validateBatch']);
    Route::post('trainings/{training}/certificates', [CertificatesController::class, 'issue'])->whereUuid('training');
    Route::post('certificates/{id}/reissue', [CertificatesController::class, 'reissue'])->whereUuid('id');
});

// Impresión (con sesión) y verificación pública (sin sesión, con límite) de certificados y fotochecks.
Route::middleware(['auth:sanctum', 'company', 'module:CAP'])->get('cap/certificates/{id}/print', [PrintController::class, 'certificate'])->whereUuid('id');
Route::middleware(['auth:sanctum', 'company', 'module:FOT'])->get('fot/credentials/{id}/print', [PrintController::class, 'credential'])->whereUuid('id');
Route::middleware('throttle:30,1')->prefix('public/verify')->group(function () {
    Route::get('certificate/{code}', [PrintController::class, 'verifyCertificate'])->where('code', '[A-Za-z0-9-]{4,40}')
        ->withoutMiddleware('throttle:30,1')->middleware('throttle:cert-verify');
    Route::get('credential/{token}', [PrintController::class, 'verifyCredential'])->where('token', '[A-Za-z0-9]{8,64}')
        ->withoutMiddleware('throttle:30,1')->middleware('throttle:cred-verify');
    // RN-FOT-05: foto del titular (si el tipo la muestra) con enlace firmado que vence a los 10 minutos.
    Route::get('credential/{token}/photo', [PrintController::class, 'credentialPhoto'])->where('token', '[A-Za-z0-9]{8,64}')
        ->middleware('signed')->name('public.credential.photo');
    // SCR-CAP-12/13: página pública de verificación de una empresa (nombre, texto propio y si está activa).
    Route::get('company/{company}', [PrintController::class, 'verifyPage'])->whereUuid('company')
        ->withoutMiddleware('throttle:30,1')->middleware('throttle:cert-verify');
});
// Enlace firmado temporal (30 días) para vista previa PDF del certificado enviado por correo a contratistas o externos.
Route::middleware(['signed', 'throttle:30,1'])
    ->get('public/certificates/{company}/{id}/pdf', [PrintController::class, 'publicCertificatePdf'])
    ->whereUuid(['company', 'id'])
    ->name('public.certificate.pdf');

// Programa de capacitación (M-PCA SCR-PCA-01/03): vista anual temas × meses y matriz puesto × tema.
Route::middleware(['auth:sanctum', 'company', 'module:PCA'])->get('pca/overview', ProgramOverviewController::class);
// M-PCA flujo 1: temas mínimos y del sector propuestos para el programa en borrador.
Route::middleware(['auth:sanctum', 'company', 'module:PCA'])->prefix('pca/programs/{id}')->whereUuid('id')->controller(ProgramTopicsController::class)->group(function () {
    Route::get('suggested-topics', 'index');
    Route::post('suggested-topics', 'store');
});
// M-PCA RN-PCA-06: nueva versión del programa aprobado.
Route::middleware(['auth:sanctum', 'company', 'module:PCA'])->post('pca/programs/{id}/new-version', ProgramVersionController::class)->whereUuid('id');

// Firma en pantalla, vencimientos y reentrenamiento, reportes, verificación pública y disponibilidad del capacitador (M-CAP SCR-CAP-05/09/13/14, RN-CAP-16).
Route::middleware(['auth:sanctum', 'company', 'module:CAP'])->prefix('cap')->group(function () {
    Route::post('attendances/{id}/sign', [CapToolsController::class, 'sign'])->whereUuid('id')->middleware('throttle:60,1');
    Route::get('expirations', [CapToolsController::class, 'expirations']);
    Route::post('expirations/retrain', [CapToolsController::class, 'retrain']);
    Route::post('expirations/recommend', [CapToolsController::class, 'recommend']);
    Route::get('reports.xlsx', [CapToolsController::class, 'report']);
    Route::get('report', [CapToolsController::class, 'printable']);
    Route::get('verification', [CapToolsController::class, 'verification']);
    Route::put('verification', [CapToolsController::class, 'setVerification']);
    Route::get('sessions/{id}/trainer-check', [CapToolsController::class, 'trainerCheck'])->whereUuid('id');
});
