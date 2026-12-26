<?php

use App\Modules\PSI\TeleworkController;
use App\Modules\TRB\WorkerAppAuthController;
use App\Modules\TRB\WorkerConsentController;
use App\Modules\TRB\WorkerFileController;
use App\Modules\TRB\WorkerHealthController;
use App\Modules\TRB\WorkerImport;
use App\Modules\TRB\WorkerPortalController;
use App\Modules\TRB\WorkerRequirements;
use App\Modules\TRB\WorkerSelfController;
use Illuminate\Support\Facades\Route;

// Trabajadores (M-TRB): semáforo de requisitos y carga desde Excel. La ficha y el legajo: /records/TRB/...
Route::middleware(['auth:sanctum', 'company', 'module:TRB'])->prefix('trb')->group(function () {
    Route::get('workers/requirements', WorkerRequirements::class)->middleware('permission:trb.workers.read');
    Route::get('workers/{id}/legajo', [WorkerFileController::class, 'legajo'])->whereUuid('id');
    // SCR-TRB-03: consentimiento de datos del trabajador (worker_consents) con la versión del texto vigente.
    Route::get('consent-text', [WorkerConsentController::class, 'text']);
    Route::get('workers/{id}/consents', [WorkerConsentController::class, 'index'])->whereUuid('id');
    Route::post('workers/{id}/consents', [WorkerConsentController::class, 'store'])->whereUuid('id')->middleware('throttle:30,1');
    Route::middleware('permission:trb.workers.create')->group(function () {
        Route::get('imports/template', [WorkerImport::class, 'template']);
        Route::post('imports/preview', [WorkerImport::class, 'preview'])->middleware('throttle:30,1');
        Route::post('imports', [WorkerImport::class, 'import'])->middleware('throttle:10,1');
    });
    // Cargas anteriores (bulk_imports) y su detalle por fila (SCR-TRB-05).
    Route::middleware('permission:trb.bulk_imports.read')->group(function () {
        Route::get('imports', [WorkerImport::class, 'history']);
        Route::get('imports/{id}', [WorkerImport::class, 'show'])->whereUuid('id');
    });
});

// App del trabajador (docs/07 §5.2): activación con DNI + código o enlace, luego ingreso con DNI + PIN en su equipo.
Route::middleware('throttle:login')->prefix('auth/worker')->group(function () {
    Route::get('activation', [WorkerAppAuthController::class, 'preview']);
    Route::post('activate', [WorkerAppAuthController::class, 'activate'])->middleware('captcha');
});
Route::middleware('throttle:20,1')->post('auth/worker/pin', [WorkerAppAuthController::class, 'pin']);
// Nombre de docs/08-api.md §1.
Route::middleware('throttle:20,1')->post('auth/worker/pin-login', [WorkerAppAuthController::class, 'pin']);
Route::middleware(['auth:sanctum', 'company', 'module:TRB'])->prefix('trb/workers/{id}/app-access')->whereUuid('id')->group(function () {
    Route::get('/', [WorkerAppAuthController::class, 'status']);
    Route::post('/', [WorkerAppAuthController::class, 'issue'])->middleware('throttle:20,1');
    Route::delete('devices/{device}', [WorkerAppAuthController::class, 'revokeDevice']);
});

// Lo mío en la app del trabajador: solo los datos del trabajador vinculado a la membresía activa.
// docs/08 §9 y §2: nombres del contrato para lo mismo que /me/worker/health/results y /me/worker/accesses.
Route::middleware(['auth:sanctum', 'company'])->group(function () {
    Route::get('me/medical-results', [WorkerHealthController::class, 'results']);
    Route::get('me/sensitive-accesses', [WorkerSelfController::class, 'accesses']);
});
Route::middleware(['auth:sanctum', 'company'])->prefix('me/worker')->group(function () {
    Route::get('/', [WorkerSelfController::class, 'home']);
    Route::patch('profile', [WorkerSelfController::class, 'profile']);
    Route::get('credential', [WorkerSelfController::class, 'credential']);
    Route::get('pending', [WorkerSelfController::class, 'pending']);
    Route::get('notifications', [WorkerSelfController::class, 'notifications']);
    Route::post('notifications/read-all', [WorkerSelfController::class, 'readNotifications']);
    Route::get('items/{kind}/{id}', [WorkerSelfController::class, 'item'])->where('kind', '[a-z]{3,12}');
    Route::post('sign', [WorkerSelfController::class, 'sign'])->middleware('throttle:20,1');
    Route::get('trainings', [WorkerSelfController::class, 'trainings']);
    Route::get('iperc', [WorkerSelfController::class, 'iperc']);
    Route::get('risst', [WorkerSelfController::class, 'risst']);
    Route::get('maps', [WorkerSelfController::class, 'maps']);
    Route::get('surveys/{id}', [WorkerSelfController::class, 'survey'])->whereUuid('id');
    Route::post('surveys/{id}', [WorkerSelfController::class, 'answerSurvey'])->whereUuid('id')->middleware('throttle:20,1');
    Route::get('telework/{id}', [TeleworkController::class, 'mine'])->whereUuid('id');
    Route::get('telework/{id}/form', [TeleworkController::class, 'form'])->whereUuid('id')->middleware('throttle:30,1');
    Route::post('telework/{id}/instructed', [TeleworkController::class, 'instructed'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('telework/{id}/submit', [TeleworkController::class, 'submit'])->whereUuid('id')->middleware('throttle:20,1');
    Route::get('ppe', [WorkerSelfController::class, 'ppe']);
    Route::post('ppe/{id}/replacement', [WorkerSelfController::class, 'ppeReplacement'])->whereUuid('id')->middleware('throttle:20,1');
    Route::get('reports', [WorkerSelfController::class, 'reports']);
    Route::get('actions', [WorkerSelfController::class, 'actions']);
    Route::get('accesses', [WorkerSelfController::class, 'accesses']);
    Route::get('emergency', [WorkerSelfController::class, 'emergency']);
    Route::get('equipment/{id}', [WorkerSelfController::class, 'equipment'])->whereUuid('id');
    Route::post('equipment/{id}/report', [WorkerSelfController::class, 'equipmentReport'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('actions/{id}/evidence', [WorkerSelfController::class, 'actionEvidence'])->whereUuid('id')->middleware('throttle:30,1');
    Route::get('health', [WorkerHealthController::class, 'summary']);
    Route::post('health/reauth', [WorkerHealthController::class, 'reauth'])->middleware('throttle:10,1');
    Route::get('health/results', [WorkerHealthController::class, 'results']);
    Route::get('health/shared', [WorkerHealthController::class, 'shared']);
    Route::get('health/files/{file}', [WorkerHealthController::class, 'file'])->whereUuid('file');
    // Historias pendientes, grupo 2 (TRB-04, SEC-03, PTR-04).
    Route::get('documents', [WorkerPortalController::class, 'documents']);
    Route::get('documents/{id}/file', [WorkerPortalController::class, 'documentFile'])->whereUuid('id')->middleware('throttle:30,1');
    Route::get('privacy', [WorkerPortalController::class, 'privacy']);
    Route::post('consents', [WorkerPortalController::class, 'consent'])->middleware('throttle:20,1');
    Route::post('arco', [WorkerPortalController::class, 'arco'])->middleware('throttle:10,1');
    Route::get('permits', [WorkerPortalController::class, 'permits']);
});
