<?php

use App\Modules\PSI\ErgoToolsController;
use App\Modules\PSI\InstrumentsController;
use App\Modules\PSI\PsiController;
use App\Modules\PSI\StandingRestController;
use App\Modules\PSI\TeleworkController;
use Illuminate\Support\Facades\Route;

// Encuesta psicosocial anónima (M-PSI): enlace con sesión y respuesta pública con enlace firmado.
Route::middleware(['auth:sanctum', 'company', 'module:PSI'])->get('psi/surveys/{id}/link', [PsiController::class, 'link'])->whereUuid('id');
Route::middleware(['auth:sanctum', 'company', 'module:PSI'])->get('psi/surveys/{id}/results.xlsx', [PsiController::class, 'resultsXlsx'])->whereUuid('id');
Route::middleware('throttle:20,1')->prefix('public/psi/{company}/{survey}/{sig}')->group(function () {
    Route::get('/', [PsiController::class, 'show']);
    Route::post('/', [PsiController::class, 'answer']);
});

// Ergonomía: RULA, OWAS, lista de la R.M. 375 e informe por puesto; cuestionario psicosocial propio con versiones (M-PSI SCR-PSI-01/02, RN-PSI-04, §11).
Route::middleware(['auth:sanctum', 'company', 'module:PSI'])->prefix('psi')->group(function () {
    Route::post('rula', [ErgoToolsController::class, 'rula']);
    Route::post('owas', [ErgoToolsController::class, 'owas']);
    Route::get('rm375', [ErgoToolsController::class, 'rm375Items']);
    Route::post('rm375', [ErgoToolsController::class, 'rm375']);
    Route::get('ergonomics/report', [ErgoToolsController::class, 'report']);
    // Normas de 2026: descanso sentado (Ley 32721), teletrabajo (R.M. 051-2026-TR) y seguimiento del monitoreo psicosocial.
    Route::get('standing-rest', [StandingRestController::class, 'index']);
    Route::post('standing-rest', [StandingRestController::class, 'store']);
    Route::post('standing-rest/{position}/inspection', [StandingRestController::class, 'inspect'])->whereUuid('position');
    Route::get('telework', [TeleworkController::class, 'index']);
    Route::post('telework', [TeleworkController::class, 'store']);
    Route::post('telework/{id}/visit', [TeleworkController::class, 'visit'])->whereUuid('id');
    Route::post('telework/{id}/close', [TeleworkController::class, 'close'])->whereUuid('id');
    Route::get('surveys/{id}/follow-up', [PsiController::class, 'followUp'])->whereUuid('id');
    Route::post('surveys/{id}/actions', [PsiController::class, 'action'])->whereUuid('id');
    Route::get('instruments', [InstrumentsController::class, 'index']);
    Route::post('instruments', [InstrumentsController::class, 'store']);
    Route::put('instruments/{id}', [InstrumentsController::class, 'update'])->whereUuid('id');
    Route::post('instruments/{id}/publish', [InstrumentsController::class, 'publish'])->whereUuid('id');
});
