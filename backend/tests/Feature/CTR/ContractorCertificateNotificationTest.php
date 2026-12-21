<?php

// Punto 1 (M-CAP §10): correo opcional en contractor_workers, aviso dual (trabajador de contratista por correo con
// enlace PDF + administrador de contratista en la app y por correo) al validar o anular certificados, y vista previa PDF.

use App\Modules\AUL\LearnerMail;
use App\Modules\USR\Mail\AccountInvitationMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $GLOBALS['ctr_cert_emails'] = [];
    Mail::fake();
});

afterEach(function () {
    DB::rollBack();
    $platform = DB::connection('pgsql_owner');
    foreach ($GLOBALS['ctr_cert_emails'] as $email) {
        $u = $platform->selectOne('select id from users where lower(email) = ?', [$email]);
        if ($u) {
            $platform->delete('delete from personal_access_tokens where tokenable_id = ?', [$u->id]);
            $platform->delete('delete from users where id = ?', [$u->id]);
        }
    }
});

it('guarda el correo opcional del trabajador de contratista, avisa a ambos al validar o anular y sirve PDF con vista previa', function () {
    $h = fn () => authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $adminEmail = 'ctr.cert.'.Str::lower(Str::random(6)).'@escudo.test';
    $GLOBALS['ctr_cert_emails'][] = $adminEmail;

    $inv = $this->postJson('/api/v1/ctr/invitations', [
        'ruc' => '20100070970',
        'legal_name' => 'Servicios Certificados SAC',
        'admin_email' => $adminEmail,
        'admin_name' => 'Elena Admin',
        'services_description' => 'Soldadura industrial',
        'risk_level' => 'high',
    ], $h())->assertCreated();
    $contractorId = $inv->json('data.contractor_id');

    $url = null;
    Mail::assertSent(AccountInvitationMail::class, function ($m) use (&$url) {
        $url = $m->url;

        return true;
    });
    $this->postJson('/api/v1/auth/invitations/'.basename((string) $url).'/accept', [
        'password' => DEMO_PASSWORD,
        'password_confirmation' => DEMO_PASSWORD,
    ])->assertOk();
    $ch = fn () => authHeaders(tokenFor($adminEmail), HUAYLAS_ID);

    // Correo inválido se rechaza.
    $this->postJson('/api/v1/ctr/portal/workers', [
        'document_type' => 'DNI',
        'document_number' => '45678912',
        'first_name' => 'Carlos',
        'paternal_last_name' => 'Paredes',
        'email' => 'correo-malo',
    ], $ch())->assertStatus(422);

    // Alta con correo válido (se cifra en BD y se devuelve legible en el portal).
    $workerEmail = 'carlos.paredes.'.Str::lower(Str::random(4)).'@contratista.test';
    $cw = $this->postJson('/api/v1/ctr/portal/workers', [
        'document_type' => 'DNI',
        'document_number' => '45678912',
        'first_name' => 'Carlos',
        'paternal_last_name' => 'Paredes',
        'position_text' => 'Soldador',
        'email' => $workerEmail,
    ], $ch())->assertCreated()->json('data.id');

    \App\Core\Tenancy\DbContext::setCompany(HUAYLAS_ID);
    $rawEmail = DB::selectOne('select email from contractor_workers where id = ?', [$cw])->email;
    expect($rawEmail)->toStartWith(\App\Core\Support\FieldCipher::PREFIX);

    $portalBefore = $this->getJson('/api/v1/ctr/portal', $ch())->assertOk();
    $wRow = collect($portalBefore->json('data.workers'))->firstWhere('id', $cw);
    expect($wRow['email'])->toBe($workerEmail);

    // Emitir certificado real vía sesión realizada + asistencia de trabajador de contratista.
    $training = $this->postJson('/api/v1/records/CAP/trainings', [
        'title' => 'Trabajo seguro en caliente',
        'training_type' => 'specific',
        'modality' => 'in_person',
        'duration_minutes' => 120,
    ], $h())->assertCreated()->json('data.id');

    $session = $this->postJson('/api/v1/records/CAP/training_sessions', [
        'training_id' => $training,
        'starts_at' => '2026-12-20T09:00:00-05:00',
        'ends_at' => '2026-12-20T11:00:00-05:00',
        'status' => 'scheduled',
    ], $h())->assertCreated()->json('data.id');

    $this->postJson('/api/v1/records/CAP/training_attendances', [
        'session_id' => $session,
        'contractor_worker_id' => $cw,
        'attended' => true,
        'hours' => 2,
        'check_in_method' => 'list',
    ], $h())->assertCreated();

    $this->patchJson("/api/v1/records/CAP/training_sessions/{$session}", [
        'status' => 'held',
    ], $h())->assertOk();

    Mail::fake();
    $this->postJson("/api/v1/cap/trainings/{$training}/certificates", [], $h())
        ->assertOk()
        ->assertJsonPath('data.issued', 1);

    \App\Core\Tenancy\DbContext::setCompany(HUAYLAS_ID);
    $cert = DB::selectOne('select id, certificate_code from training_certificates where training_id = ? and contractor_worker_id = ?', [$training, $cw]);
    expect($cert)->not->toBeNull();
    $certId = $cert->id;

    // Aviso por correo al trabajador de contratista con enlace PDF.
    $pdfUrl = null;
    Mail::assertSent(LearnerMail::class, function (LearnerMail $m) use ($workerEmail, $cert, &$pdfUrl) {
        if (! $m->hasTo($workerEmail)) {
            return false;
        }
        if (preg_match('#https?://[^\s]+/public/certificates/[^\s]+#', $m->body, $matches)) {
            $pdfUrl = rtrim($matches[0], '.');
        }

        return str_contains($m->title, 'certificado') && str_contains($m->body, $cert->certificate_code);
    });

    // Aviso por correo también al contacto del contratista.
    Mail::assertSent(LearnerMail::class, fn (LearnerMail $m) => $m->hasTo($adminEmail) && str_contains($m->body, 'Carlos Paredes'));

    // Aviso en la app para el administrador de contratista.
    $adminUserId = DB::selectOne('select id from app_auth_lookup_user(?)', [$adminEmail])->id;
    \App\Core\Tenancy\DbContext::setCompany(HUAYLAS_ID);
    $notif = DB::selectOne(
        "select event_code, title from notifications where recipient_user_id = ? and subject_id = ? and event_code = 'cap.certificate_valid'",
        [$adminUserId, $certId]
    );
    expect($notif)->not->toBeNull();

    // El enlace firmado del correo abre el PDF con Content-Disposition: inline (vista previa en el navegador).
    expect($pdfUrl)->not->toBeNull();
    $parsed = parse_url($pdfUrl);
    $path = ($parsed['path'] ?? '').(isset($parsed['query']) ? '?'.$parsed['query'] : '');
    $pdfRes = $this->get($path)->assertOk();
    expect($pdfRes->headers->get('Content-Type'))->toContain('application/pdf');
    expect($pdfRes->headers->get('Content-Disposition'))->toContain('inline');
    expect(substr((string) $pdfRes->getContent(), 0, 4))->toBe('%PDF');

    // El administrador del contratista ve el certificado en su portal y puede abrir la vista previa (/print).
    $portalAfter = $this->getJson('/api/v1/ctr/portal', $ch())->assertOk();
    $wAfter = collect($portalAfter->json('data.workers'))->firstWhere('id', $cw);
    expect($wAfter['certificates'])->toHaveCount(1)
        ->and($wAfter['certificates'][0]['id'])->toBe($certId);
    $this->getJson("/api/v1/cap/certificates/{$certId}/print", $ch())
        ->assertOk()
        ->assertJsonPath('data.holder_name', 'Carlos Paredes');

    // Al anular el certificado, se vuelve a avisar a ambos (trabajador y contratista).
    Mail::fake();
    $this->patchJson("/api/v1/records/CAP/training_certificates/{$certId}", [
        'status' => 'voided',
        'void_reason' => 'Error de código',
    ], $h())->assertOk();

    Mail::assertSent(LearnerMail::class, fn (LearnerMail $m) => $m->hasTo($workerEmail) && str_contains($m->title, 'anulado'));
    Mail::assertSent(LearnerMail::class, fn (LearnerMail $m) => $m->hasTo($adminEmail) && str_contains($m->title, 'anulado'));
    \App\Core\Tenancy\DbContext::setCompany(HUAYLAS_ID);
    $voidNotif = DB::selectOne(
        "select event_code from notifications where recipient_user_id = ? and subject_id = ? and event_code = 'cap.certificate_voided'",
        [$adminUserId, $certId]
    );
    expect($voidNotif)->not->toBeNull();
});
