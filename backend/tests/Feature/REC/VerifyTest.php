<?php

// Certificado y fotocheck: datos para imprimir con QR y verificación pública sin sesión (registrada).

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

it('verifica públicamente un certificado solo si la empresa lo habilitó', function () {
    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'VER-S', 'name' => 'Sede verificación'], $h)->json('data.id');
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '71717171', 'first_name' => 'Ana', 'paternal_last_name' => 'Lima'], $h)->json('data.id');
    $t = $this->postJson('/api/v1/records/CAP/trainings', ['title' => 'Trabajo en altura', 'training_type' => 'specific', 'modality' => 'in_person', 'duration_minutes' => 240,
        'certificate_validity_months' => 12], $h)->json('data.id');
    $s = $this->postJson('/api/v1/records/CAP/training_sessions', ['training_id' => $t, 'session_number' => 1, 'starts_at' => now()->subHours(5)->toIso8601String(),
        'ends_at' => now()->subHour()->toIso8601String(), 'site_id' => $site], $h)->json('data.id');
    $this->postJson('/api/v1/records/CAP/training_attendances', ['session_id' => $s, 'worker_id' => $w, 'hours' => 4, 'check_in_method' => 'list'], $h)->assertCreated();
    $this->patchJson("/api/v1/records/CAP/training_sessions/{$s}", ['status' => 'held'], $h)->assertOk();
    $this->postJson("/api/v1/cap/trainings/{$t}/certificates", [], $h)->assertOk();
    $cert = $this->getJson("/api/v1/records/CAP/training_certificates?f[training_id]={$t}", $h)->json('data.0.id');

    $p = $this->getJson("/api/v1/cap/certificates/{$cert}/print", $h)->assertOk()->json('data');
    expect($p['holder_name'])->toBe('Ana Lima')->and($p['verify_url'])->toContain('/verificar/certificado/'.$p['verification_code']);

    // RN-CAP-14: el no verificable responde igual que un código inexistente, y ambas consultas quedan registradas.
    $hidden = $this->getJson('/api/v1/public/verify/certificate/'.$p['verification_code'])->assertOk()->json();
    $missing = $this->getJson('/api/v1/public/verify/certificate/NOEXISTE98765432')->assertOk()->json();
    expect($hidden)->toBe($missing)->and($hidden)->toBe(['data' => ['result' => 'invalid']]);
    // El del código inexistente queda sin empresa (ninguna lo ve); el del no verificable, en la bitácora de la empresa.
    $prev = (string) DB::selectOne("select current_setting('app.company_id', true) as c")->c;
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect((int) DB::selectOne("select count(*) as n from certificate_verifications where queried_code = ? and result = 'not_public'", [substr(strtoupper($p['verification_code']), 0, 4).'…'])->n)->toBe(1);
    // RN-CAP-07: en la base no queda el código del QR, solo su huella.
    $row = DB::selectOne('select verification_code, encode(verification_hash, \'hex\') as h from training_certificates where id = ?', [$cert]);
    expect($row->verification_code)->toBeNull()->and($row->h)->toBe(hash('sha256', strtoupper($p['verification_code'])));
    DB::select("select set_config('app.company_id', ?, false)", [$prev]);
    $this->patchJson("/api/v1/records/CAP/training_certificates/{$cert}", ['public_verification_enabled' => true], $h)->assertOk();
    $this->getJson('/api/v1/public/verify/certificate/'.$p['verification_code'])->assertOk()
        ->assertJsonPath('data.result', 'valid')->assertJsonPath('data.holder_name', 'Ana Lima')->assertJsonMissingPath('data.worker_id');
    // Un QR impreso antes del cambio (código aleatorio viejo) sigue verificándose por su huella.
    DB::update("update training_certificates set legacy_verification_hash = sha256(convert_to('VIEJO1234567890AB', 'UTF8')) where id = ?", [$cert]);
    $this->getJson('/api/v1/public/verify/certificate/viejo-1234567890ab')->assertOk()->assertJsonPath('data.result', 'valid');
    $this->getJson('/api/v1/public/verify/certificate/NOEXISTE12345678')->assertOk()->assertJsonPath('data.result', 'invalid');
    DB::select("select set_config('app.company_id', ?, false)", [ANDINAS_ID]);
    expect(DB::table('certificate_verifications')->where('certificate_id', $cert)->count())->toBe(3);
});

it('verifica el fotocheck por su QR en la garita', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '72727272', 'first_name' => 'Luz', 'paternal_last_name' => 'Rey'], $h)->json('data.id');
    $type = $this->postJson('/api/v1/records/FOT/credential_types', ['code' => 'FOT-V', 'name' => 'Fotocheck', 'validity_months' => 12, 'applies_to' => 'workers'], $h)->json('data.id');
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $h)->assertCreated()->json('data.id');
    $url = $this->getJson("/api/v1/fot/credentials/{$cred}/print", $h)->assertOk()->json('data.verify_url');
    $token = basename($url);
    $this->getJson("/api/v1/public/verify/credential/{$token}")->assertOk()->assertJsonPath('data.result', 'enabled')->assertJsonPath('data.name', 'Luz Rey');
    // RN-FOT-06: un token inexistente responde igual que uno revocado: «no habilitado», sin datos de la persona.
    $this->getJson('/api/v1/public/verify/credential/ABCDEF0123456789')->assertOk()->assertJsonPath('data.result', 'not_enabled')->assertJsonMissingPath('data.name');
});
