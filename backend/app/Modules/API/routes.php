<?php

use App\Modules\API\ApiCredentialsController;
use App\Modules\API\ExternalApiController;
use Illuminate\Support\Facades\Route;

// API e integraciones (M-API RN-API-03): los secretos se muestran una sola vez (al crear o al rotar).
Route::middleware(['auth:sanctum', 'company', 'module:API'])->group(function () {
    Route::get('api-clients/usage.xlsx', [ApiCredentialsController::class, 'usage']);
    Route::post('api-clients/{id}/rotate-secret', [ApiCredentialsController::class, 'rotateClient'])->whereUuid('id');
    // RN-API-01: aprobación de la lectura de la aptitud (alcance fitness.read) por el administrador de la cuenta o el médico ocupacional.
    Route::post('api-clients/{id}/fitness-approval', [ApiCredentialsController::class, 'approveFitness'])->whereUuid('id');
    Route::delete('api-clients/{id}/fitness-approval', [ApiCredentialsController::class, 'withdrawFitness'])->whereUuid('id');
    Route::post('webhooks/{id}/rotate-secret', [ApiCredentialsController::class, 'rotateWebhook'])->whereUuid('id');
    Route::post('webhooks/{id}/test', [ApiCredentialsController::class, 'testWebhook'])->whereUuid('id')->middleware('throttle:10,1');
});

// API pública: /api/public/v1 (routes/api.php) y, por compatibilidad, /api/v1/ext/v1 y el token en /api/v1/ext/oauth/token.
Route::prefix('ext/v1')->group(__DIR__.'/public_routes.php');
Route::middleware('throttle:30,1')->post('ext/oauth/token', [ExternalApiController::class, 'token']);
