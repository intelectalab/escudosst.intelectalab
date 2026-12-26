<?php

use App\Modules\EMO\EmoClinicalController;
use Illuminate\Support\Facades\Route;

// EMO clínico bajo el contrato /medical/... (docs/08 §9 y §18): base médica, re-autenticación, auditoría y Cache-Control: no-store.
Route::middleware(['auth:sanctum', 'company', 'module:EMO', 'no.store'])->prefix('medical')->group(function () {
    Route::get('medical-exams', [EmoClinicalController::class, 'index']);
    Route::get('medical-exams/{exam}', [EmoClinicalController::class, 'showExam'])->whereUuid('exam');
    Route::post('medical-exams/{exam}/fitness', [EmoClinicalController::class, 'issueFitness'])->whereUuid('exam');
    Route::post('medical-exams/{exam}/files', [EmoClinicalController::class, 'upload'])->whereUuid('exam');
    Route::get('medical-exam-files/{file}/download', [EmoClinicalController::class, 'download'])->whereUuid('file');
    Route::post('medical-exam-files/{file}/link', [EmoClinicalController::class, 'link'])->whereUuid('file')->middleware('throttle:30,1');
    Route::get('orders/{order}/clinical', [EmoClinicalController::class, 'show'])->whereUuid('order');
    Route::put('orders/{order}/clinical', [EmoClinicalController::class, 'save'])->whereUuid('order');
    Route::get('workers/{worker}/history', [EmoClinicalController::class, 'history'])->whereUuid('worker');
});

// EMO clínico (M-EMO SCR-EMO-03/05): alias compatibles en /emo/...; las órdenes y la aptitud (base principal) siguen en /records/EMO/...
Route::middleware(['auth:sanctum', 'company', 'module:EMO', 'no.store'])->prefix('emo')->group(function () {
    Route::post('reauth', [EmoClinicalController::class, 'reauth'])->middleware('throttle:10,1');
    Route::get('orders/{order}/clinical', [EmoClinicalController::class, 'show'])->whereUuid('order');
    Route::put('orders/{order}/clinical', [EmoClinicalController::class, 'save'])->whereUuid('order');
    Route::post('exams/{exam}/files', [EmoClinicalController::class, 'upload'])->whereUuid('exam');
    Route::get('files/{file}', [EmoClinicalController::class, 'download'])->whereUuid('file');
    // RN-EMO-09: enlace firmado de vida medical_signed_url_ttl.
    Route::post('files/{file}/link', [EmoClinicalController::class, 'link'])->whereUuid('file')->middleware('throttle:30,1');
    Route::get('workers/{worker}/history', [EmoClinicalController::class, 'history'])->whereUuid('worker');
    // ESC-EMO-05: sábana de resultados de la clínica, con vista previa.
    Route::post('results/import/preview', [\App\Modules\EMO\EmoImport::class, 'preview'])->middleware('throttle:30,1');
    Route::post('results/import', [\App\Modules\EMO\EmoImport::class, 'import'])->middleware('throttle:10,1');
    // Protocolos por puesto (SCR-EMO-06), sin datos clínicos.
    Route::get('protocols', [\App\Modules\EMO\ProtocolsController::class, 'index']);
    Route::post('protocols', [\App\Modules\EMO\ProtocolsController::class, 'save']);
    Route::patch('positions/{id}', [\App\Modules\EMO\ProtocolsController::class, 'position'])->whereUuid('id');
    Route::get('orders/{order}/exposures', [\App\Modules\EMO\ProtocolsController::class, 'orderExposures'])->whereUuid('order');
});

// Programación de EMO sin datos clínicos: vencidos por sede y puesto y órdenes en lote (M-EMO SCR-EMO-01).
Route::middleware(['auth:sanctum', 'company', 'module:EMO'])->prefix('emo')->group(function () {
    Route::get('due', [\App\Modules\EMO\EmoScheduleController::class, 'due']);
    Route::post('orders/bulk', [\App\Modules\EMO\EmoScheduleController::class, 'bulk']);
});

// RN-EMO-09: descarga del archivo médico con el enlace firmado (sin sesión; exige la clave médica aún vigente).
Route::middleware(['signed', 'throttle:30,1'])->get('public/emo/files/{company}/{file}', [EmoClinicalController::class, 'signed'])
    ->whereUuid(['company', 'file'])->name('emo.files.signed');

// Reportes de EMO (M-EMO §11) sin datos clínicos: cumplimiento por sede y puesto, aptitud agregada y restricciones funcionales.
Route::middleware(['auth:sanctum', 'company', 'module:EMO'])->prefix('emo/reports')->group(function () {
    Route::get('compliance', [\App\Modules\EMO\EmoReportsController::class, 'compliance']);
    Route::get('compliance.xlsx', [\App\Modules\EMO\EmoReportsController::class, 'complianceXlsx']);
    Route::get('fitness', [\App\Modules\EMO\EmoReportsController::class, 'fitness']);
    Route::get('restrictions', [\App\Modules\EMO\EmoReportsController::class, 'restrictions']);
    Route::get('restrictions.xlsx', [\App\Modules\EMO\EmoReportsController::class, 'restrictionsXlsx']);
});
