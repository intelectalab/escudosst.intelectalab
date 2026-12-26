<?php

use App\Modules\SUN\DiagnosisController;
use App\Modules\SUN\DossierBuilder;
use App\Modules\SUN\DossierIntegrity;
use App\Modules\SUN\DossierItemsController;
use App\Modules\SUN\DossierPrint;
use App\Modules\SUN\DossierZip;
use App\Modules\SUN\MedicalApprovalController;
use App\Modules\SUN\SelfDiagnosisController;
use App\Modules\SUN\ShareLinkController;
use Illuminate\Support\Facades\Route;

// Modo inspección SUNAFIL: armar el expediente con los datos de la empresa (M-SUN), el PDF único foliado y compartirlo con un enlace temporal.
Route::middleware(['auth:sanctum', 'company', 'module:SUN', 'permission:sun.inspection_dossiers.read'])->prefix('sun')->group(function () {
    Route::get('diagnosis', DiagnosisController::class);
    Route::get('diagnosis/evidence-options', [DiagnosisController::class, 'evidenceOptions']);
    Route::post('diagnosis/{code}/evidence', [DiagnosisController::class, 'link'])->where('code', '[a-z0-9_]+');
    Route::post('diagnosis/{code}/action', [DiagnosisController::class, 'createAction'])->where('code', '[a-z0-9_]+');
    Route::delete('diagnosis/{code}/evidence/{document}', [DiagnosisController::class, 'unlink'])->where('code', '[a-z0-9_]+')->whereUuid('document');
    // Armar el expediente cambia su alcance y estado y crea una versión: no basta con verlo (revisión de seguridad).
    Route::post('dossiers/{dossier}/build', DossierBuilder::class)->whereUuid('dossier')->middleware('permission:sun.inspection_dossiers.generate');
    Route::get('dossiers/{dossier}/status', [DossierBuilder::class, 'status'])->whereUuid('dossier');
    Route::get('dossiers/{dossier}/versions', [DossierBuilder::class, 'versions'])->whereUuid('dossier');
    Route::get('dossiers/{dossier}/zip', DossierZip::class)->whereUuid('dossier');
    Route::get('dossiers/{dossier}/print', DossierPrint::class)->whereUuid('dossier');
    Route::get('dossiers/{dossier}/integrity', DossierIntegrity::class)->whereUuid('dossier');
    Route::get('dossiers/{dossier}/share-links', [ShareLinkController::class, 'index'])->whereUuid('dossier');
    Route::get('dossiers/{dossier}/items', [DossierItemsController::class, 'index'])->whereUuid('dossier');
    Route::patch('dossiers/{dossier}/items/{id}', [DossierItemsController::class, 'update'])->whereUuid(['dossier', 'id']);
    Route::post('dossiers/{dossier}/evidence', [DossierItemsController::class, 'evidence'])->whereUuid('dossier');
    Route::put('dossiers/{dossier}/order', [DossierItemsController::class, 'order'])->whereUuid('dossier');
    Route::post('dossiers/{dossier}/share', [ShareLinkController::class, 'store'])->whereUuid('dossier');
    Route::post('share-links/{id}/approve', [ShareLinkController::class, 'approve'])->whereUuid('id');
    Route::post('share-links/{id}/reject', [ShareLinkController::class, 'reject'])->whereUuid('id');
    Route::post('share-links/{id}/revoke', [ShareLinkController::class, 'revoke'])->whereUuid('id');
});
Route::middleware('throttle:30,1')->get('public/sun/{company}/{token}', [ShareLinkController::class, 'show']);
Route::middleware('throttle:10,1')->get('public/sun/{company}/{token}/download', [ShareLinkController::class, 'download']);
// ESC-SUN-04: el inspector comprueba si una huella corresponde a este expediente (responde solo sí o no).
Route::middleware('throttle:30,1')->get('public/sun/{company}/{token}/verify', [ShareLinkController::class, 'verify']);
Route::middleware('throttle:60,1')->get('public/sun/{company}/{token}/items/{item}', [ShareLinkController::class, 'item'])->whereUuid('item');
Route::middleware('throttle:60,1')->get('public/sun/{company}/{token}/items/{item}/files/{file}', [ShareLinkController::class, 'itemFile'])->whereUuid(['item', 'file']);
Route::middleware(['auth:sanctum', 'company', 'module:SUN', 'permission:sun.self_diagnostics.read'])->prefix('sun/self-diagnostics')->group(function () {
    Route::post('', [SelfDiagnosisController::class, 'store']);
    Route::get('monthly', [SelfDiagnosisController::class, 'monthly']);
    Route::get('{id}', [SelfDiagnosisController::class, 'show'])->whereUuid('id');
});
// RN-SUN-07: el médico ocupacional aprueba (o no) incluir la constancia de aptitud de cada trabajador en el expediente.
Route::middleware(['auth:sanctum', 'company', 'module:SUN', 'permission:sun.dossier_items.approve'])->prefix('sun')->group(function () {
    Route::get('medical-approvals', [MedicalApprovalController::class, 'index']);
    Route::post('dossier-items/{id}/approve', [MedicalApprovalController::class, 'approve'])->whereUuid('id');
    Route::post('dossier-items/{id}/reject', [MedicalApprovalController::class, 'reject'])->whereUuid('id');
});
