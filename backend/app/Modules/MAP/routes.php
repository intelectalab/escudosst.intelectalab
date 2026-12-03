<?php

use App\Modules\MAP\LegendController;
use Illuminate\Support\Facades\Route;

// Mapa de riesgos (M-MAP): leyenda con vínculos al IPERC para la vista principal y el afiche. Plano y marcadores: /records/MAP/...
Route::middleware(['auth:sanctum', 'company', 'module:MAP', 'permission:map.risk_maps.read'])->prefix('map')->group(function () {
    Route::get('maps/{id}/legend', LegendController::class)->whereUuid('id');
    Route::get('overview', [\App\Modules\MAP\OverviewController::class, 'overview']);
    Route::get('current', [\App\Modules\MAP\OverviewController::class, 'current']);
    // RN-MAP-07: pictogramas de la biblioteca controlada que puede elegir el editor.
    Route::get('pictograms', [\App\Modules\MAP\PictogramsController::class, 'active']);
    Route::get('pictograms/{id}/image', [\App\Modules\MAP\PictogramsController::class, 'companyImage'])->whereUuid('id');
});

// RN-MAP-07: biblioteca controlada de pictogramas NTP 399.010-1 (global): la ve el equipo de la plataforma y la cambia solo el Dueño.
Route::middleware(['auth:sanctum', 'platform'])->prefix('internal/catalogs/map-pictograms')->group(function () {
    Route::get('/', [\App\Modules\MAP\PictogramsController::class, 'index']);
    Route::get('{id}/image', [\App\Modules\MAP\PictogramsController::class, 'platformImage'])->whereUuid('id');
    Route::middleware('platform.owner')->group(function () {
        Route::post('/', [\App\Modules\MAP\PictogramsController::class, 'save'])->middleware('throttle:60,1');
        Route::post('{id}', [\App\Modules\MAP\PictogramsController::class, 'save'])->whereUuid('id')->middleware('throttle:60,1');
    });
});
