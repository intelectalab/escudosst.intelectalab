<?php

use App\Modules\TEN\OnboardingController;
use Illuminate\Support\Facades\Route;

// Primeros pasos de la empresa y sus datos generales (M-TEN). Sedes, áreas, puestos y turnos: /records/TEN/...
Route::middleware(['auth:sanctum', 'company'])->prefix('ten')->group(function () {
    Route::get('onboarding', [OnboardingController::class, 'show'])->middleware('permission:ten.companies.read');
    Route::middleware('permission:ten.companies.update')->group(function () {
        Route::patch('company', [OnboardingController::class, 'update']);
        Route::match(['put', 'delete'], 'onboarding/steps/{step}', [OnboardingController::class, 'mark'])->whereIn('step', OnboardingController::STEPS);
        Route::post('onboarding/dismiss', [OnboardingController::class, 'dismiss']);
    });
    Route::match(['get', 'post'], 'sst-model', [\App\Modules\TEN\TenToolsController::class, 'sstModel']);
    Route::match(['get', 'post'], 'account-companies', [\App\Modules\TEN\TenToolsController::class, 'accountCompanies']);
    Route::get('structure.xlsx', [\App\Modules\TEN\TenToolsController::class, 'structure']);
    Route::get('sst-org', [\App\Modules\TEN\TenToolsController::class, 'sstOrg']);
    Route::get('positions/{id}/sheet', [\App\Modules\TEN\TenToolsController::class, 'positionSheet'])->whereUuid('id');
    // Ubigeo del INEI cargado por la plataforma: buscar el código de una sede.
    Route::get('ubigeo', [\App\Modules\TEN\ReferenceCatalogsController::class, 'lookup'])->middleware('throttle:60,1');
});

// Ajustes propios de la empresa para datos que la ficha deja a su criterio (App\Core\Support\CompanySettings).
Route::middleware(['auth:sanctum', 'company'])->prefix('company-settings')->group(function () {
    Route::get('{module}', [\App\Modules\TEN\CompanySettingsController::class, 'index'])->where('module', '[A-Za-z]{3}');
    Route::put('{key}', [\App\Modules\TEN\CompanySettingsController::class, 'update'])->where('key', '[a-z_:.]{4,60}')->middleware('throttle:30,1');
});

// Catálogos de referencia que las fichas no traen (ubigeo INEI, trabajos prohibidos para menores, columnas obligatorias de los
// registros): los ve el equipo de la plataforma y los cambia solo el Dueño.
Route::middleware(['auth:sanctum', 'platform'])->prefix('internal/catalogs/reference')->group(function () {
    Route::get('/', [\App\Modules\TEN\ReferenceCatalogsController::class, 'summary']);
    Route::get('ubigeo', [\App\Modules\TEN\ReferenceCatalogsController::class, 'ubigeo']);
    Route::middleware('platform.owner')->group(function () {
        Route::post('ubigeo', [\App\Modules\TEN\ReferenceCatalogsController::class, 'importUbigeo'])->middleware('throttle:5,1');
        Route::post('minor-jobs', [\App\Modules\TEN\ReferenceCatalogsController::class, 'createMinorJob']);
        Route::patch('minor-jobs/{id}', [\App\Modules\TEN\ReferenceCatalogsController::class, 'updateMinorJob'])->whereUuid('id');
        Route::put('reg-columns', [\App\Modules\TEN\ReferenceCatalogsController::class, 'saveRegColumns']);
    });
});
