<?php

use App\Modules\DOC\ApprovalController;
use App\Modules\DOC\CampaignController;
use App\Modules\DOC\FilesController;
use App\Modules\DOC\ResumableUploads;
use App\Modules\DOC\UploadUrlsController;
use Illuminate\Support\Facades\Route;

// Archivos de la empresa (evidencias, fotos, planos, documentos), con empresa activa.
Route::middleware(['auth:sanctum', 'company'])->group(function () {
    Route::post('files', [FilesController::class, 'store'])->middleware('throttle:60,1');
    // docs/08 §12: subida directa con URL firmada → confirmación; descarga con URL firmada de corta duración.
    Route::post('files/upload-urls', [UploadUrlsController::class, 'create'])->middleware('throttle:60,1');
    Route::post('files/{id}/confirm', [UploadUrlsController::class, 'confirm'])->whereUuid('id')->middleware('throttle:60,1');
    Route::get('files/{id}/download-url', [UploadUrlsController::class, 'downloadUrl'])->whereUuid('id')->middleware('throttle:60,1');
    // RN-OFF-06: subida por partes que se retoma si se corta la señal.
    Route::post('files/uploads', [ResumableUploads::class, 'start'])->middleware('throttle:60,1');
    Route::get('files/uploads/{id}', [ResumableUploads::class, 'status'])->whereUuid('id');
    Route::put('files/uploads/{id}', [ResumableUploads::class, 'chunk'])->whereUuid('id')->middleware('throttle:600,1');
    Route::post('files/uploads/{id}/complete', [ResumableUploads::class, 'complete'])->whereUuid('id')->middleware('throttle:60,1');
    Route::get('files/{id}', [FilesController::class, 'show'])->whereUuid('id');
    Route::get('files/{id}/preview', [FilesController::class, 'preview'])->whereUuid('id')->middleware('throttle:120,1');
    Route::post('files/{id}/link', [FilesController::class, 'link'])->whereUuid('id')->middleware('throttle:30,1');
});
// docs/08 §12: recibe los bytes de una subida con URL firmada cuando no hay B2 (sin sesión: la firma vence con signed_url_ttl).
Route::middleware(['signed', 'throttle:60,1'])->put('public/uploads/{company}/{user}/{id}', [UploadUrlsController::class, 'put'])
    ->whereUuid(['company', 'user', 'id'])->name('files.upload.put');
// RN-DOC-07: descarga con enlace firmado de corta duración (signed_url_ttl), sin sesión.
Route::middleware(['signed', 'throttle:60,1'])->get('public/files/{company}/{id}', [FilesController::class, 'signed'])
    ->whereUuid(['company', 'id'])->name('public.files.signed');

// Bandeja de aprobación (SCR-DOC-04), ficha con cargos y campaña de cargos (SCR-DOC-02/05).
Route::middleware(['auth:sanctum', 'company', 'module:DOC'])->prefix('doc')->group(function () {
    Route::get('inbox', [ApprovalController::class, 'inbox'])->middleware('permission:doc.document_versions.read');
    Route::post('versions/{id}/approve', [ApprovalController::class, 'approve'])->whereUuid('id')->middleware('throttle:10,1');
    Route::post('versions/{id}/return', [ApprovalController::class, 'giveBack'])->whereUuid('id');
    Route::get('documents/{id}/sheet', [CampaignController::class, 'sheet'])->whereUuid('id');
    Route::post('documents/{id}/campaign', [CampaignController::class, 'campaign'])->whereUuid('id')->middleware('throttle:10,1');
    Route::post('documents/{id}/remind', [CampaignController::class, 'remind'])->whereUuid('id');
});
