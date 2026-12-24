<?php

use App\Modules\COM\CommitteeController;
use App\Modules\COM\ElectionController;
use App\Modules\COM\VoteLinkController;
use Illuminate\Support\Facades\Route;

// Comité SST (M-COM): elección electrónica, comité vigente y actas. Los registros (comités, integrantes, reuniones,
// acuerdos): /records/COM/...
Route::middleware(['auth:sanctum', 'company', 'module:COM'])->prefix('com')->group(function () {
    Route::get('committee', [CommitteeController::class, 'current'])->middleware('permission:com.committees.read');
    Route::post('meetings/{id}/notify', [CommitteeController::class, 'notify'])->whereUuid('id')->middleware('permission:com.committee_meetings.update');
    Route::get('meetings/{id}/minutes', [CommitteeController::class, 'minutes'])->whereUuid('id')->middleware('permission:com.committee_meetings.read');
    Route::get('committees/{id}/minutes-book', [CommitteeController::class, 'minutesBook'])->whereUuid('id')->middleware('permission:com.committee_meetings.read');
    Route::post('meetings/{id}/attendance', [CommitteeController::class, 'attendance'])->whereUuid('id')->middleware('permission:com.committee_meetings.update');
    // Un integrante avisa que no puede ir o propone un tema; lo suyo lo puede retirar.
    Route::post('meetings/{id}/absence', [CommitteeController::class, 'absence'])->whereUuid('id')->middleware(['permission:com.committee_meetings.read', 'throttle:20,1']);
    Route::post('meetings/{id}/topics', [CommitteeController::class, 'proposeTopic'])->whereUuid('id')->middleware(['permission:com.committee_meetings.read', 'throttle:20,1']);
    Route::delete('meetings/{id}/topics/{topic}', [CommitteeController::class, 'withdrawTopic'])->whereUuid(['id', 'topic'])->middleware('permission:com.committee_meetings.read');
    Route::post('meetings/{id}/request-signatures', [CommitteeController::class, 'requestSignatures'])->whereUuid('id')->middleware('permission:com.committee_meetings.update');

    Route::middleware('permission:com.elections.read')->group(function () {
        Route::get('elections', [ElectionController::class, 'index']);
        Route::get('elections/{id}', [ElectionController::class, 'show'])->whereUuid('id');
        Route::get('elections/{id}/roll', [ElectionController::class, 'roll'])->whereUuid('id');
        Route::get('elections/{id}/minutes', [ElectionController::class, 'minutes'])->whereUuid('id');
    });
    Route::post('elections', [ElectionController::class, 'store'])->middleware('permission:com.elections.create');
    Route::middleware('permission:com.elections.update')->group(function () {
        Route::patch('elections/{id}', [ElectionController::class, 'update'])->whereUuid('id');
        Route::post('elections/{id}/convene', [ElectionController::class, 'convene'])->whereUuid('id');
        Route::post('elections/{id}/open-nominations', [ElectionController::class, 'openNominations'])->whereUuid('id');
        Route::post('elections/{id}/open-voting', [ElectionController::class, 'openVoting'])->whereUuid('id');
        Route::post('elections/{id}/publish', [ElectionController::class, 'publish'])->whereUuid('id');
        Route::post('elections/{id}/certify', [ElectionController::class, 'certify'])->whereUuid('id');
        Route::post('elections/{id}/cancel', [ElectionController::class, 'cancel'])->whereUuid('id');
        Route::patch('elections/{id}/roll/{rollId}', [ElectionController::class, 'updateRoll'])->whereUuid('id');
        Route::post('elections/{id}/candidates', [ElectionController::class, 'addCandidate'])->whereUuid('id');
        Route::post('elections/{id}/candidates/{cid}/review', [ElectionController::class, 'review'])->whereUuid('id');
        // Credenciales de voto por enlace para quienes no tienen usuario de la app (RN-COM-03). Ver o reimprimir entrega
        // los enlaces vigentes: queda en este grupo (quien organiza la elección) y cada entrega se anota en audit_logs.
        Route::get('elections/{id}/credentials', [VoteLinkController::class, 'credentials'])->whereUuid('id');
        Route::post('elections/{id}/credentials', [VoteLinkController::class, 'issue'])->whereUuid('id');
    });
    Route::get('my-election', [VoteLinkController::class, 'mine']);
    Route::post('elections/{id}/close', [ElectionController::class, 'close'])->whereUuid('id')->middleware('permission:com.elections.close');
    Route::post('elections/{id}/apply', [ElectionController::class, 'apply'])->whereUuid('id')->middleware('permission:com.election_candidates.create');
    Route::get('elections/{id}/ballot', [ElectionController::class, 'ballot'])->whereUuid('id')->middleware('permission:com.election_ballots.vote');
    Route::post('elections/{id}/vote', [ElectionController::class, 'vote'])->whereUuid('id')->middleware(['permission:com.election_ballots.vote', 'throttle:10,1']);
});

// Voto por enlace sin sesión (M-COM RN-COM-03): el token de un solo uso del elector.
Route::middleware('throttle:30,1')->get('public/com/vote/{company}/{token}', [VoteLinkController::class, 'show']);
Route::middleware('throttle:10,1')->post('public/com/vote/{company}/{token}', [VoteLinkController::class, 'vote']);
