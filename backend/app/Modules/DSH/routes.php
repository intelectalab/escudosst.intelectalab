<?php

use App\Modules\DSH\Http\DashboardController;
use App\Modules\DSH\Http\KpiCatalogController;
use Illuminate\Support\Facades\Route;

// Tablero e indicadores (M-DSH), con empresa activa.
Route::middleware(['auth:sanctum', 'company', 'module:DSH', 'permission:dsh.dashboards.read'])->prefix('dsh')->group(function () {
    Route::get('overview', [DashboardController::class, 'overview']);
    Route::get('history', [DashboardController::class, 'history']);
    Route::get('boards', [DashboardController::class, 'boards']);
    Route::post('boards', [DashboardController::class, 'saveBoard']);
    Route::delete('boards/{id}', [DashboardController::class, 'deleteBoard'])->whereUuid('id');
    Route::get('catalog', [KpiCatalogController::class, 'index']);
    Route::post('catalog', [KpiCatalogController::class, 'store']);
    Route::put('catalog/{code}', [KpiCatalogController::class, 'update'])->where('code', '[a-z0-9_]+');
    Route::get('population', [KpiCatalogController::class, 'population']);
    Route::get('population/contractors', [KpiCatalogController::class, 'contractors'])->middleware('throttle:60,1');
    Route::get('history.xlsx', [DashboardController::class, 'history']);
    Route::post('history/reprocess', [DashboardController::class, 'reprocess'])->middleware(['permission:dsh.kpi_snapshots.generate', 'throttle:10,1']);
    Route::get('group', [DashboardController::class, 'group']);
    Route::get('clients', [DashboardController::class, 'clients']);
    Route::get('home', \App\Modules\DSH\Http\HomeController::class);
    Route::get('management-summary.pdf', [\App\Modules\DSH\Http\HomeController::class, 'managementSummary'])->middleware(['permission:dsh.kpi_snapshots.export', 'throttle:20,1']);
});

// Inicio propio de quien no ve el tablero de la empresa (contratista, capacitador, participante externo): solo su bloque.
Route::middleware(['auth:sanctum', 'company'])->prefix('dsh/home')->group(function () {
    Route::get('mine', [\App\Modules\DSH\Http\PersonalHomeController::class, 'show']);
    Route::get('codes', [\App\Modules\DSH\Http\PersonalHomeController::class, 'codes'])->middleware('throttle:20,1');
});
