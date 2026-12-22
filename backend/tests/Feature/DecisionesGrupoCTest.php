<?php

// Decisiones de seguridad aprobadas el 22/12 (grupo C):
//  1. ACC: la notificación a la autoridad se puede registrar con una fecha pasada (entre el evento y ahora), pero si no es
//     «ahora» (más de 10 minutos antes) se pide el motivo (event_notifications.late_reason).
//  3. Firmas: desde el registro genérico no se pone la firma de un trabajador a su nombre (ats_participants.signed_at); firma
//     él mismo desde su app o con la firma asistida de «Firmas del equipo» (quien asiste queda como testigo).

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
});

/** Evento de hace 3 días con su notificación al MTPE pendiente: [headers, id de la notificación]. */
function dgcNotification($test): array
{
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $site = $test->postJson('/api/v1/records/TEN/sites', ['code' => 'DGC-'.random_int(1000, 999999), 'name' => 'Planta grupo C'], $h)->json('data.id');
    $id = $test->postJson('/api/v1/records/ACC/sst_events', ['event_type' => 'disabling_accident', 'occurred_at' => now()->subDays(3)->toIso8601String(),
        'site_id' => $site, 'description' => 'Golpe en la mano al mover una caja'], $h)->assertCreated()->json('data.id');
    $n = $test->getJson("/api/v1/records/ACC/event_notifications?f[event_id]={$id}&f[authority]=mtpe_sat", $h)->json('data.0.id');

    return [$h, $n];
}

it('la notificación con fecha pasada pide el motivo; con el motivo se registra', function () {
    [$h, $n] = dgcNotification($this);
    $past = now()->subDay()->toIso8601String();

    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n}", ['status' => 'sent', 'notified_at' => $past, 'notification_number' => 'SAT-C-1'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('late_reason');
    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n}", ['status' => 'sent', 'notified_at' => $past, 'notification_number' => 'SAT-C-1', 'late_reason' => '   '], $h)
        ->assertStatus(422)->assertJsonValidationErrors('late_reason');
    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n}", ['status' => 'sent', 'notified_at' => $past, 'notification_number' => 'SAT-C-1',
        'late_reason' => 'Se notificó en la SAT ayer; la constancia se registra hoy.'], $h)
        ->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.late_reason', 'Se notificó en la SAT ayer; la constancia se registra hoy.');

    // Editar después las notas de la notificación ya registrada no vuelve a pedir el motivo.
    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n}", ['notes' => 'Constancia en el archivo físico.'], $h)->assertOk();

    // El motivo aparece en el reporte de notificaciones del evento.
    $event = $this->getJson("/api/v1/records/ACC/event_notifications/{$n}", $h)->json('data.event_id');
    $row = collect($this->getJson("/api/v1/reports/sst_events/{$event}/notifications", $h)->assertOk()->json('data.notifications'))->firstWhere('notification_number', 'SAT-C-1');
    expect($row['late_reason'])->toBe('Se notificó en la SAT ayer; la constancia se registra hoy.');
});

it('la notificación registrada «ahora» no pide motivo', function () {
    [$h, $n] = dgcNotification($this);
    // Sin fecha: la pone el servidor (now()).
    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n}", ['status' => 'sent', 'notification_number' => 'SAT-C-2'], $h)->assertOk();

    [$h, $n2] = dgcNotification($this);
    $this->patchJson("/api/v1/records/ACC/event_notifications/{$n2}", ['status' => 'sent', 'notified_at' => now()->subMinutes(2)->toIso8601String(),
        'notification_number' => 'SAT-C-3'], $h)->assertOk();
});

it('la firma de un trabajador en el ATS no se registra a mano desde el registro genérico', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'ATS' and deleted_at is null", [HUAYLAS_ID]);
    $site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
    $ats = DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, status) values (?, ?, 'Cambio de luminaria', ?, current_date, 'draft') returning id",
        [HUAYLAS_ID, 'ATS-DGC-'.random_int(1000, 9999999), $site])->id;
    $dni = (string) random_int(83000000, 83999999);
    $w = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                         values (?, ?, decode(md5(?), 'hex'), 'Firmante', 'GrupoC', 'active') returning id", [HUAYLAS_ID, $dni, $dni])->id;
    $dni2 = (string) random_int(84000000, 84999999);
    $w2 = DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status)
                          values (?, ?, decode(md5(?), 'hex'), 'Otro', 'GrupoC', 'active') returning id", [HUAYLAS_ID, $dni2, $dni2])->id;
    $p = DB::selectOne("insert into ats_participants (company_id, ats_form_id, worker_id, role) values (?, ?, ?, 'executor') returning id", [HUAYLAS_ID, $ats, $w])->id;

    // El Jefe SST no pone la firma a nombre del trabajador: ni al editar ni al agregarlo ya «firmado».
    $this->patchJson("/api/v1/records/ATS/ats_participants/{$p}", ['signed_at' => now()->toIso8601String()], $h)
        ->assertStatus(422)->assertJsonValidationErrors('signed_at');
    $this->postJson('/api/v1/records/ATS/ats_participants', ['ats_form_id' => $ats, 'worker_id' => $w2, 'role' => 'executor', 'signed_at' => now()->toIso8601String()], $h)
        ->assertStatus(422)->assertJsonValidationErrors('signed_at');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select signed_at from ats_participants where id = ?', [$p])->signed_at)->toBeNull();

    // El camino es la firma asistida: el trabajador firma con su trazo y quien asiste queda como testigo.
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    $sig = $this->postJson("/api/v1/ats/participants/{$p}/sign", ['assisted' => true, 'image' => $png], $h)->assertCreated()->json('data.signature_id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne('select signature_id, signed_at from ats_participants where id = ?', [$p]))->signature_id->toBe($sig)
        ->and(DB::selectOne('select method, signer_worker_id from signatures where id = ?', [$sig]))->toMatchArray(['method' => 'assisted_in_person', 'signer_worker_id' => $w]);

    // Una firma ya registrada no se borra desde la ficha.
    $this->patchJson("/api/v1/records/ATS/ats_participants/{$p}", ['signed_at' => null], $h)->assertStatus(409);
});
