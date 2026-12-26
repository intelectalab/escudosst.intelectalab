<?php

use App\Modules\API\ExternalApiController;
use Illuminate\Support\Facades\Route;

/*
| API pública para integraciones (docs/09 §7, M-API). Se sirve en /api/public/v1 (versión vigente) y, por compatibilidad con
| las integraciones ya conectadas, también en /api/v1/ext/v1. Contrato: api/openapi.yaml (lo verifica ApiContractFitnessTest).
*/
Route::get('{resource}', [ExternalApiController::class, 'index'])->where('resource', '[a-z_]{3,30}');
// Trabajadores (alcance workers.write).
Route::post('workers', [ExternalApiController::class, 'storeWorker']);
Route::patch('workers/{id}', [ExternalApiController::class, 'updateWorker']);
// Lote de trabajadores con resultado por fila (mismo alcance).
Route::post('workers/batch', [ExternalApiController::class, 'storeWorkerBatch']);
Route::get('workers/batch/{id}', [ExternalApiController::class, 'workerBatch']);
// Áreas y puestos (alcances areas.write y positions.write).
Route::post('areas', [ExternalApiController::class, 'storeArea']);
Route::patch('areas/{id}', [ExternalApiController::class, 'updateArea']);
Route::post('positions', [ExternalApiController::class, 'storePosition']);
Route::patch('positions/{id}', [ExternalApiController::class, 'updatePosition']);
// Capacitaciones, sesiones y asistencias (alcance trainings.write), con las mismas reglas que las pantallas de CAP.
Route::post('trainings', [ExternalApiController::class, 'storeTraining']);
Route::patch('trainings/{id}', [ExternalApiController::class, 'updateTraining']);
Route::post('training_sessions', [ExternalApiController::class, 'storeSession']);
Route::patch('training_sessions/{id}', [ExternalApiController::class, 'updateSession']);
Route::post('attendances', [ExternalApiController::class, 'storeAttendance']);
Route::patch('attendances/{id}', [ExternalApiController::class, 'updateAttendance']);
// Token OAuth2 «client credentials».
Route::middleware('throttle:30,1')->post('oauth/token', [ExternalApiController::class, 'token']);
