<?php

// App del trabajador (docs/07 §5.2, docs/10 §5): activación con DNI + código de un solo uso, PIN ligado al equipo con
// bloqueo por intentos, datos solo propios en /me/worker/* y resultados médicos con re-autenticación.

use App\Modules\EMO\MedicalCipher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

/** Trabajador nuevo de Huaylas creado por el Jefe SST. */
function wappWorker(string $dni, string $first): string
{
    return test()->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => $first, 'paternal_last_name' => 'Prueba'],
        authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertCreated()->json('data.id');
}

/** Genera la activación (código y enlace) desde la ficha del trabajador. */
function wappIssue(string $workerId): array
{
    return test()->postJson("/api/v1/trb/workers/{$workerId}/app-access", [], authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertCreated()->json('data');
}

/** Activa la app con DNI + código y devuelve la respuesta (sesión + equipo). */
function wappActivate(string $dni, string $code, string $pin = '482613', ?string $device = null): array
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/worker/activate', ['dni' => $dni, 'code' => $code, 'pin' => $pin, 'pin_confirmation' => $pin,
        'device_uid' => $device ?? 'wdev-'.uniqid()])->assertCreated()->json();
}

/** Inserta con la empresa fijada (solo para preparar datos de la prueba). */
function wappAs(string $company, callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [$company]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

it('activa con DNI + código de un solo uso y rechaza DNI ajeno, código usado, reemplazado o vencido', function () {
    $w = wappWorker('71717171', 'Lucía');
    $a = wappIssue($w);
    expect($a['code'])->toMatch('/^\d{8}$/')->and($a['link'])->toContain('/mi/activar?t=');

    // DNI que no es el del trabajador → mismo error que un código inválido.
    $this->postJson('/api/v1/auth/worker/activate', ['dni' => '72727272', 'code' => $a['code'], 'pin' => '482613', 'pin_confirmation' => '482613', 'device_uid' => 'wdev-x'])
        ->assertStatus(410)->assertJsonPath('type', 'activation_invalid');
    // PIN débil.
    $this->postJson('/api/v1/auth/worker/activate', ['dni' => '71717171', 'code' => $a['code'], 'pin' => '123456', 'pin_confirmation' => '123456', 'device_uid' => 'wdev-x'])
        ->assertStatus(422)->assertJsonValidationErrors('pin');

    $s = wappActivate('71717171', $a['code']);
    expect($s['token'])->not->toBeEmpty()->and($s['company_id'])->toBe(HUAYLAS_ID)->and($s['device']['secret'])->toHaveLength(48);
    // Cuenta con rol trabajador ligada a la ficha.
    $m = wappAs(HUAYLAS_ID, fn () => DB::selectOne('select r.code, m.status from memberships m join roles r on r.id = m.role_id where m.worker_id = ?', [$w]));
    expect($m->code)->toBe('worker')->and($m->status)->toBe('active');
    $this->getJson('/api/v1/me/worker', authHeaders($s['token'], HUAYLAS_ID))->assertOk()->assertJsonPath('data.worker.id', $w);

    // Un solo uso.
    $this->postJson('/api/v1/auth/worker/activate', ['dni' => '71717171', 'code' => $a['code'], 'pin' => '482613', 'pin_confirmation' => '482613', 'device_uid' => 'wdev-y'])
        ->assertStatus(410);

    // Una activación nueva anula la anterior; el enlace también sirve.
    $old = wappIssue($w);
    $new = wappIssue($w);
    $this->postJson('/api/v1/auth/worker/activate', ['dni' => '71717171', 'code' => $old['code'], 'pin' => '482613', 'pin_confirmation' => '482613', 'device_uid' => 'wdev-z'])
        ->assertStatus(410);
    $t = substr($new['link'], strpos($new['link'], '?t=') + 3);
    $this->getJson('/api/v1/auth/worker/activation?t='.$t)->assertOk()->assertJsonPath('data.first_name', 'Lucía');

    // Vencida.
    $this->travel((int) config('escudo.worker_app.activation_hours') + 1)->hours();
    $this->postJson('/api/v1/auth/worker/activate', ['t' => $t, 'pin' => '482613', 'pin_confirmation' => '482613', 'device_uid' => 'wdev-z'])->assertStatus(410);
});

it('ingresa con DNI + PIN solo desde el equipo activado y bloquea tras varios PIN equivocados', function () {
    wappWorker('73737373', 'Mario');
    $w = wappAs(HUAYLAS_ID, fn () => DB::selectOne("select id from workers where first_name = 'Mario' and paternal_last_name = 'Prueba' order by created_at desc limit 1")->id);
    $s = wappActivate('73737373', wappIssue($w)['code'], '582917');
    $body = ['company_id' => HUAYLAS_ID, 'device_id' => $s['device']['id'], 'device_secret' => $s['device']['secret'], 'dni' => '73737373', 'pin' => '582917'];

    app('auth')->forgetGuards();
    $ok = $this->postJson('/api/v1/auth/worker/pin-login', $body)->assertOk()->assertJsonPath('company_id', HUAYLAS_ID)->json('token');
    $this->getJson('/api/v1/me/worker', authHeaders($ok, HUAYLAS_ID))->assertOk();

    // Otro equipo (secreto distinto) → no activado.
    $this->postJson('/api/v1/auth/worker/pin', ['device_secret' => str_repeat('x', 48)] + $body)->assertStatus(401)->assertJsonPath('type', 'device_unknown');
    // DNI ajeno → mismo error que un PIN equivocado.
    $this->postJson('/api/v1/auth/worker/pin', ['dni' => '70000000'] + $body)->assertStatus(401)->assertJsonPath('type', 'invalid_credentials');

    $max = (int) config('escudo.worker_app.pin_max_attempts');
    for ($i = 1; $i < $max - 1; $i++) {
        $this->postJson('/api/v1/auth/worker/pin', ['pin' => '000000'] + $body)->assertStatus(401);
    }
    // El último intento fallido bloquea; luego ni el PIN correcto entra.
    $this->postJson('/api/v1/auth/worker/pin', ['pin' => '000000'] + $body)->assertStatus(423)->assertJsonPath('type', 'pin_locked');
    $this->postJson('/api/v1/auth/worker/pin', $body)->assertStatus(423);

    $this->travel((int) config('escudo.worker_app.pin_lock_minutes') + 1)->minutes();
    $this->postJson('/api/v1/auth/worker/pin', $body)->assertOk();

    // El PIN queda con hash, nunca en claro.
    $hash = wappAs(HUAYLAS_ID, fn () => DB::selectOne('select pin_hash from workers where id = ?', [$w])->pin_hash);
    expect($hash)->not->toContain('582917')->and(password_verify('582917', $hash))->toBeTrue();
});

it('devuelve solo los datos propios: el id de otro trabajador responde 404', function () {
    $a = wappWorker('74747474', 'Ana');
    $b = wappWorker('75757575', 'Beto');
    $sa = wappActivate('74747474', wappIssue($a)['code'], '397154');
    [$mine, $theirs] = wappAs(HUAYLAS_ID, function () use ($a, $b) {
        $item = DB::selectOne("insert into ppe_items (company_id, code, name, category) values (?, 'EPP-WAPP', 'Guantes anticorte', 'hand') returning id", [HUAYLAS_ID])->id;
        $ins = fn ($w) => DB::selectOne("insert into ppe_deliveries (company_id, worker_id, ppe_item_id, quantity, delivered_at, expires_on, status) values (?, ?, ?, 1, now(), current_date + 90, 'pending_signature') returning id",
            [HUAYLAS_ID, $w, $item])->id;

        return [$ins($a), $ins($b)];
    });
    $h = authHeaders($sa['token'], HUAYLAS_ID);

    $pending = collect($this->getJson('/api/v1/me/worker/pending', $h)->assertOk()->json('data'));
    expect($pending->where('kind', 'ppe')->pluck('id')->all())->toBe([$mine]);
    expect(collect($this->getJson('/api/v1/me/worker/ppe', $h)->assertOk()->json('data'))->pluck('id')->all())->toBe([$mine]);

    $this->getJson("/api/v1/me/worker/items/ppe/{$theirs}", $h)->assertNotFound();
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $theirs, 'pin' => '397154', 'read_confirmed' => true], $h)->assertNotFound();

    $this->getJson("/api/v1/me/worker/items/ppe/{$mine}", $h)->assertOk()->assertJsonPath('data.signed', false);
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $mine, 'pin' => '000000', 'read_confirmed' => true], $h)->assertStatus(422)->assertJsonValidationErrors('pin');
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $mine, 'pin' => '397154', 'read_confirmed' => true], $h)->assertOk()->assertJsonPath('data.status', 'signed');
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $mine, 'pin' => '397154', 'read_confirmed' => true], $h)->assertStatus(409);
    $sig = wappAs(HUAYLAS_ID, fn () => DB::selectOne('select s.method, s.signer_worker_id from ppe_deliveries d join signatures s on s.id = d.signature_id where d.id = ?', [$mine]));
    expect($sig->method)->toBe('pin')->and($sig->signer_worker_id)->toBe($a);

    // Los registros del trabajador por el motor común también se limitan a los suyos.
    $ids = collect($this->getJson('/api/v1/records/EPP/ppe_deliveries', $h)->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toContain($mine)->not->toContain($theirs);

    // Archivos: solo los suyos o los documentos que la empresa publica; el de otra ficha responde 403.
    [$ownFile, $otherFile] = wappAs(HUAYLAS_ID, function () use ($a, $b) {
        $ins = fn ($w) => Storage::disk('local')->put("wapp/{$w}.pdf", '%PDF-1.4') ? DB::selectOne("insert into files (company_id, bucket, object_key, original_name, mime_type, size_bytes, sha256, module_code, entity_type, entity_id, status, exif_stripped)
            values (?, 'local', 'wapp/'||?||'.pdf', 'x.pdf', 'application/pdf', 8, decode('00', 'hex'), 'TRB', 'workers', ?, 'available', false) returning id", [HUAYLAS_ID, $w, $w])->id : null;

        return [$ins($a), $ins($b)];
    });
    $this->get("/api/v1/files/{$ownFile}", $h)->assertOk();
    $this->get("/api/v1/files/{$otherFile}", $h)->assertForbidden();
});

it('muestra los resultados médicos propios solo con re-autenticación por PIN', function () {
    DB::connection('medical')->beginTransaction();
    try {
        $a = wappWorker('76767676', 'Rosa');
        $b = wappWorker('77777777', 'Pedro');
        $sa = wappActivate('76767676', wappIssue($a)['code'], '614285');
        $med = DB::connection('medical');
        $med->select("select set_config('app.company_id', ?, false), set_config('app.reauth_session_id', ?, false)", [HUAYLAS_ID, (string) Str::uuid()]);
        foreach ([[$a, 'Audiometría normal'], [$b, 'Espirometría con hallazgo']] as [$w, $res]) {
            $med->insert("insert into medical_exams (company_id, worker_id, exam_type, exam_on, results_summary, fitness_result, status) values (?, ?, 'periodic', current_date, ?, 'fit', 'validated')",
                [HUAYLAS_ID, $w, MedicalCipher::encrypt(json_encode(['results' => [['exam' => 'Examen', 'result' => $res]]]))]);
        }
        $med->select("select set_config('app.company_id', '', false), set_config('app.reauth_session_id', '', false)");
        $h = authHeaders($sa['token'], HUAYLAS_ID);

        // Sin re-autenticación: solo la aptitud (sin datos clínicos) y los resultados piden el PIN.
        $this->getJson('/api/v1/me/worker/health', $h)->assertOk();
        $this->getJson('/api/v1/me/worker/health/results', $h)->assertStatus(401)->assertJsonPath('type', 'reauth_required');
        $this->postJson('/api/v1/me/worker/health/reauth', ['pin' => '111199'], $h)->assertStatus(422);
        $r = $this->postJson('/api/v1/me/worker/health/reauth', ['pin' => '614285'], $h)->assertOk()->json('data.reauth_id');

        $exams = $this->getJson('/api/v1/me/worker/health/results', $h + ['X-Medical-Reauth' => $r])->assertOk()->json('data.exams');
        expect($exams)->toHaveCount(1)->and($exams[0]['results'][0]['result'])->toBe('Audiometría normal');
        $log = wappAs(HUAYLAS_ID, fn () => DB::selectOne('select role_code, worker_id from sensitive_access_logs where reauth_session_id = ? order by created_at desc limit 1', [$r]));
        expect($log->role_code)->toBe('worker')->and($log->worker_id)->toBe($a);

        // La clave médica de otra persona no sirve.
        $this->getJson('/api/v1/me/worker/health/results', $h + ['X-Medical-Reauth' => (string) Str::uuid()])->assertStatus(401)->assertJsonPath('type', 'reauth_required');

        // Rutas del contrato (docs/08 §9): POST /auth/reauth con el PIN y la clave en X-Reauth-Token para /me/medical-results;
        // quién accedió a sus datos en /me/sensitive-accesses (lo mismo que /me/worker/accesses).
        $this->postJson('/api/v1/auth/reauth', ['pin' => '111199'], $h)->assertStatus(422);
        $t = $this->postJson('/api/v1/auth/reauth', ['pin' => '614285'], $h)->assertOk()->json('data.reauth_token');
        expect($this->getJson('/api/v1/me/medical-results', $h + ['X-Reauth-Token' => $t])->assertOk()->json('data.exams'))->toHaveCount(1);
        $this->getJson('/api/v1/me/medical-results', $h)->assertStatus(401)->assertJsonPath('type', 'reauth_required');
        expect($this->getJson('/api/v1/me/sensitive-accesses', $h)->assertOk()->json('data'))->toBe($this->getJson('/api/v1/me/worker/accesses', $h)->json('data'));
    } finally {
        DB::connection('medical')->rollBack();
    }
});

it('solo quien gestiona trabajadores genera la activación', function () {
    $a = wappWorker('78787878', 'Iris');
    $s = wappActivate('78787878', wappIssue($a)['code'], '805371');
    $this->postJson("/api/v1/trb/workers/{$a}/app-access", [], authHeaders($s['token'], HUAYLAS_ID))->assertForbidden();
    $this->getJson("/api/v1/trb/workers/{$a}/app-access", authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertOk()
        ->assertJsonPath('data.devices', 1)->assertJsonPath('data.pending_activation', false);
});

it('liga el reporte del trabajador a su ficha y lo muestra en Mis reportes (anónimo no)', function () {
    $a = wappWorker('79797979', 'Nora');
    $s = wappActivate('79797979', wappIssue($a)['code'], '295846');
    $h = authHeaders($s['token'], HUAYLAS_ID);
    $id = $this->postJson('/api/v1/records/ACT/substandard_reports', ['report_type' => 'unsafe_condition', 'description' => 'Cable pelado en la línea 2'], $h)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/records/ACT/substandard_reports', ['report_type' => 'unsafe_act', 'description' => 'Sin arnés en altura', 'is_anonymous' => true], $h)->assertCreated();
    $mine = collect($this->getJson('/api/v1/me/worker/reports', $h)->assertOk()->json('data'));
    expect($mine->pluck('id')->all())->toBe([$id]);
    expect(wappAs(HUAYLAS_ID, fn () => DB::selectOne('select reporter_worker_id from substandard_reports where id = ?', [$id])->reporter_worker_id))->toBe($a);
});

it('lista los celulares activados y al quitar uno su PIN deja de servir y se cierran las sesiones', function () {
    $w = wappWorker('77117711', 'Rosa');
    $s = wappActivate('77117711', wappIssue($w)['code'], '715293', 'wdev-rosa');
    $boss = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);

    $st = $this->getJson("/api/v1/trb/workers/{$w}/app-access", $boss)->assertOk()->json('data');
    expect($st['devices'])->toBe(1)->and($st['device_list'][0]['id'])->toBe($s['device']['id']);

    $this->deleteJson("/api/v1/trb/workers/{$w}/app-access/devices/{$s['device']['id']}", [], $boss)->assertOk();
    expect($this->getJson("/api/v1/trb/workers/{$w}/app-access", $boss)->json('data.devices'))->toBe(0);
    $this->deleteJson("/api/v1/trb/workers/{$w}/app-access/devices/{$s['device']['id']}", [], $boss)->assertNotFound();

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/me/worker', authHeaders($s['token'], HUAYLAS_ID))->assertUnauthorized();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/worker/pin-login', ['company_id' => HUAYLAS_ID, 'device_id' => $s['device']['id'], 'device_secret' => $s['device']['secret'],
        'dni' => '77117711', 'pin' => '715293'])->assertStatus(401);
});

it('pone las charlas y los ATS por firmar en sus pendientes y los firma con el PIN', function () {
    $w = wappWorker('77227722', 'Luis');
    $s = wappActivate('77227722', wappIssue($w)['code'], '628417');
    [$att, $part] = wappAs(HUAYLAS_ID, function () use ($w) {
        $talk = DB::selectOne("insert into safety_talks (company_id, topic, content, talk_on, status) values (?, 'Uso de arnés', 'Revisa tu arnés antes de subir.', current_date, 'closed') returning id", [HUAYLAS_ID])->id;
        $att = DB::selectOne("insert into talk_attendances (company_id, safety_talk_id, worker_id, attended_at, method) values (?, ?, ?, now(), 'signature') returning id", [HUAYLAS_ID, $talk, $w])->id;
        $site = DB::selectOne('select id from sites where company_id = ? order by is_main desc limit 1', [HUAYLAS_ID])->id;
        $form = DB::selectOne("insert into ats_forms (company_id, code, task, site_id, performed_on, status) values (?, 'ATS-WAPP', 'Cambio de luminaria', ?, current_date, 'draft') returning id", [HUAYLAS_ID, $site])->id;
        DB::insert("insert into ats_steps (company_id, ats_form_id, step_number, description, hazards, controls) values (?, ?, 1, 'Bloquear energía', '[\"Contacto eléctrico\"]', '[\"Candado y tarjeta\"]')", [HUAYLAS_ID, $form]);
        $part = DB::selectOne("insert into ats_participants (company_id, ats_form_id, worker_id, role) values (?, ?, ?, 'executor') returning id", [HUAYLAS_ID, $form, $w])->id;

        return [$att, $part];
    });
    $h = authHeaders($s['token'], HUAYLAS_ID);

    $kinds = collect($this->getJson('/api/v1/me/worker/pending', $h)->assertOk()->json('data'))->map(fn ($i) => $i['kind'].':'.$i['id'])->all();
    expect($kinds)->toContain("talk:{$att}")->toContain("ats:{$part}");

    $this->getJson("/api/v1/me/worker/items/ats/{$part}", $h)->assertOk()->assertJsonPath('data.signed', false)
        ->assertJsonPath('data.content_html', fn ($v) => str_contains($v, 'Bloquear energía') && str_contains($v, 'Candado y tarjeta'));
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'talk', 'id' => $att, 'pin' => '628417', 'read_confirmed' => true], $h)->assertOk();
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ats', 'id' => $part, 'pin' => '628417', 'read_confirmed' => true], $h)->assertOk();
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ats', 'id' => $part, 'pin' => '628417', 'read_confirmed' => true], $h)->assertStatus(409);

    $after = collect($this->getJson('/api/v1/me/worker/pending', $h)->json('data'))->pluck('kind')->all();
    expect($after)->not->toContain('talk')->not->toContain('ats');
    $signed = wappAs(HUAYLAS_ID, fn () => DB::selectOne('select (select signature_id from talk_attendances where id = ?) is not null as t, (select signed_at from ats_participants where id = ?) is not null as a', [$att, $part]));
    expect($signed->t)->toBeTrue()->and($signed->a)->toBeTrue();
});

it('muestra Mi IPERC con los riesgos de su puesto y firma «Lo conozco» con el PIN', function () {
    $dni = (string) random_int(78000000, 78999999);
    $w = wappWorker($dni, 'Iris');
    $pos = wappAs(HUAYLAS_ID, fn () => DB::selectOne("insert into positions (company_id, code, name) values (?, ?, 'Soldador IPERC') returning id", [HUAYLAS_ID, 'SOLD-'.random_int(1000, 999999)])->id);
    wappAs(HUAYLAS_ID, fn () => DB::update('update workers set current_position_id = ? where id = ?', [$pos, $w]));
    $s = wappActivate($dni, wappIssue($w)['code'], '591736');
    $ver = wappAs(HUAYLAS_ID, function () use ($pos) {
        $crit = DB::selectOne('select id from risk_criteria where company_id = ? or company_id is null order by company_id nulls last limit 1', [HUAYLAS_ID])->id;
        $m = DB::selectOne("insert into iperc_matrices (company_id, code, title, risk_criteria_id, position_id) values (?, ?, 'IPERC soldadura', ?, ?) returning id",
            [HUAYLAS_ID, 'IPC-W-'.random_int(1000, 999999), $crit, $pos])->id;
        $v = DB::selectOne("insert into iperc_versions (company_id, iperc_matrix_id, version_number, status, approved_at, effective_on) values (?, ?, 1, 'current', now(), current_date) returning id", [HUAYLAS_ID, $m])->id;
        DB::update('update iperc_matrices set current_version_id = ? where id = ?', [$v, $m]);
        $r = DB::selectOne("insert into iperc_rows (company_id, iperc_version_id, row_number, activity, task, hazard, risk, probability_value, severity_value, risk_level, is_significant)
            values (?, ?, 1, 'Soldadura', 'Soldar estructuras', 'Radiación por arco', 'Quemadura ocular', 2, 3, 'important', true) returning id", [HUAYLAS_ID, $v])->id;
        DB::insert("insert into iperc_controls (company_id, iperc_row_id, hierarchy, description, is_existing) values (?, ?, 'ppe', 'Careta de soldar', true)", [HUAYLAS_ID, $r]);

        return $v;
    });
    $h = authHeaders($s['token'], HUAYLAS_ID);
    wappAs(HUAYLAS_ID, fn () => DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'IPC'", [HUAYLAS_ID]));

    $d = $this->getJson('/api/v1/me/worker/iperc', $h)->assertOk()->json('data');
    $m = collect($d['matrices'])->firstWhere('version_id', $ver);
    expect($m['signed'])->toBeFalse()->and($m['rows'][0]['hazard'])->toBe('Radiación por arco')->and($m['rows'][0]['controls'][0]['description'])->toBe('Careta de soldar');
    expect(collect($this->getJson('/api/v1/me/worker/pending', $h)->json('data'))->map(fn ($i) => $i['kind'].':'.$i['id']))->toContain("iperc:{$ver}");
    $this->getJson("/api/v1/me/worker/items/iperc/{$ver}", $h)->assertOk()->assertJsonPath('data.content_html', fn ($v) => str_contains($v, 'Careta de soldar'));

    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'iperc', 'id' => $ver, 'pin' => '591736', 'read_confirmed' => true], $h)->assertOk();
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'iperc', 'id' => $ver, 'pin' => '591736', 'read_confirmed' => true], $h)->assertStatus(409);
    expect(collect($this->getJson('/api/v1/me/worker/iperc', $h)->json('data.matrices'))->firstWhere('version_id', $ver)['signed'])->toBeTrue();
});

it('«Mis acciones»: el trabajador ve las suyas, sube evidencia con foto y la envía a verificación', function () {
    $w = wappWorker('76767610', 'Iván');
    $other = wappWorker('76767611', 'Otro');
    $s = wappActivate('76767610', wappIssue($w)['code'], '375194');
    $boss = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $mk = fn ($worker) => $this->postJson('/api/v1/records/ACR/corrective_actions', ['source_type' => 'other', 'description' => 'Orden y limpieza', 'action_type' => 'corrective',
        'title' => 'Ordenar el almacén', 'due_on' => now()->addDays(7)->toDateString(), 'responsible_worker_id' => $worker], $boss)->assertCreated()->json('data.id');
    $mine = $mk($w);
    $theirs = $mk($other);
    app('auth')->forgetGuards();
    $h = authHeaders($s['token'], HUAYLAS_ID);
    expect(collect($this->getJson('/api/v1/me/worker/actions', $h)->assertOk()->json('data'))->pluck('id')->all())->toBe([$mine]);
    $this->postJson("/api/v1/me/worker/actions/{$theirs}/evidence", ['description' => 'Hecho'], $h)->assertNotFound();
    $this->postJson("/api/v1/me/worker/actions/{$mine}/evidence", [], $h)->assertStatus(422);
    $photo = UploadedFile::fake()->image('accion.jpg', 400, 300);
    $this->post("/api/v1/me/worker/actions/{$mine}/evidence", ['photo' => $photo, 'description' => 'Almacén ordenado', 'done' => '1'], $h + ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.status', 'pending_verification');
    $r = wappAs(HUAYLAS_ID, fn () => DB::selectOne('select a.status, e.evidence_type, f.exif_stripped from corrective_actions a join action_evidences e on e.corrective_action_id = a.id
                                                    join files f on f.id = e.file_id where a.id = ?', [$mine]));
    expect($r->status)->toBe('pending_verification')->and($r->evidence_type)->toBe('photo')->and($r->exif_stripped)->toBeTrue();
});

it('«Mis accesos»: el trabajador ve quién consultó sus datos sensibles, sin contenido', function () {
    $w = wappWorker('76767620', 'Ada');
    $s = wappActivate('76767620', wappIssue($w)['code'], '375196');
    wappAs(HUAYLAS_ID, fn () => DB::insert("insert into sensitive_access_logs (company_id, user_id, role_code, worker_id, resource, action, purpose, result)
        values (?, (select id from app_auth_lookup_user(?)), 'occupational_doctor', ?, 'medical_exam', 'read', 'Control periódico', 'granted')", [HUAYLAS_ID, CORPORATIVO_EMAIL, $w]));
    app('auth')->forgetGuards();
    $rows = $this->getJson('/api/v1/me/worker/accesses', authHeaders($s['token'], HUAYLAS_ID))->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['what'])->toBe('Examen médico')->and($rows[0]['purpose'])->toBe('Control periódico');
});

it('el trabajador ve el mapa de riesgos vigente de su sede y su plano, no los de otra sede ni los borradores', function () {
    $dni = (string) random_int(78000000, 78999999);
    $w = wappWorker($dni, 'Mapa');
    [$site, $other] = wappAs(HUAYLAS_ID, fn () => [
        DB::selectOne("insert into sites (company_id, code, name) values (?, ?, 'Sede del mapa') returning id", [HUAYLAS_ID, 'MAPW-'.random_int(1000, 999999)])->id,
        DB::selectOne("insert into sites (company_id, code, name) values (?, ?, 'Otra sede') returning id", [HUAYLAS_ID, 'MAPO-'.random_int(1000, 999999)])->id,
    ]);
    wappAs(HUAYLAS_ID, fn () => DB::update('update workers set current_site_id = ? where id = ?', [$site, $w]));
    $s = wappActivate($dni, wappIssue($w)['code'], '591736');
    $h = authHeaders($s['token'], HUAYLAS_ID);
    [$current, $file, $draftFile] = wappAs(HUAYLAS_ID, function () use ($site, $other) {
        $f = fn () => DB::selectOne("insert into files (company_id, bucket, object_key, original_name, mime_type, size_bytes, status) values (?, 'local', ?, 'plano.png', 'image/png', 10, 'available') returning id",
            [HUAYLAS_ID, 'test/'.bin2hex(random_bytes(6))])->id;
        $file = $f();
        $m = fn ($siteId, $status, $fileId) => DB::selectOne('insert into risk_maps (company_id, site_id, title, version_number, status, plan_file_id) values (?, ?, ?, 1, ?, ?) returning id',
            [HUAYLAS_ID, $siteId, 'Mapa '.$status, $status, $fileId])->id;
        $cur = $m($site, 'effective', $file);
        $draftFile = $f();
        $m($site, 'draft', $draftFile);
        $m($other, 'effective', $f());

        return [$cur, $file, $draftFile];
    });
    wappAs(HUAYLAS_ID, fn () => DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'MAP'", [HUAYLAS_ID]));

    expect($this->getJson('/api/v1/me/worker', $h)->json('data.modules.MAP'))->toBeTrue();
    $maps = $this->getJson('/api/v1/me/worker/maps', $h)->assertOk()->json('data');
    expect($maps)->toHaveCount(1)->and($maps[0]['map']['id'])->toBe($current)->and($maps[0]['map']['site_name'])->toBe('Sede del mapa');
    // El plano del mapa vigente lo puede abrir; el de un borrador, no.
    Storage::fake('local');
    Storage::disk('local')->put(wappAs(HUAYLAS_ID, fn () => DB::selectOne('select object_key from files where id = ?', [$file])->object_key), 'png');
    $this->get("/api/v1/files/{$file}", $h)->assertOk();
    $this->get("/api/v1/files/{$draftFile}", $h)->assertForbidden();
});

it('SCR-FIR-01: exige «He leído» y acepta solo el trazo si el método mínimo del registro lo permite (RN-FIR-08)', function () {
    $dni = (string) random_int(79000000, 79999999);
    $w = wappWorker($dni, 'Trazo');
    $s = wappActivate($dni, wappIssue($w)['code'], '264817');
    [$a, $b] = wappAs(HUAYLAS_ID, function () use ($w) {
        $item = DB::selectOne("insert into ppe_items (company_id, code, name, category) values (?, ?, 'Casco', 'head') returning id", [HUAYLAS_ID, 'EPP-TRZ-'.random_int(1000, 999999)])->id;
        $ins = fn () => DB::selectOne("insert into ppe_deliveries (company_id, worker_id, ppe_item_id, quantity, delivered_at, expires_on, status) values (?, ?, ?, 1, now(), current_date + 90, 'pending_signature') returning id",
            [HUAYLAS_ID, $w, $item])->id;

        return [$ins(), $ins()];
    });
    $h = authHeaders($s['token'], HUAYLAS_ID);
    $png = 'data:image/png;base64,'.base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

    // Sin «He leído» no se firma.
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $a, 'image' => $png], $h)->assertStatus(422)->assertJsonValidationErrors('read_confirmed');
    // Sin método mínimo configurado, basta el trazo.
    $this->getJson("/api/v1/me/worker/items/ppe/{$a}", $h)->assertOk()->assertJsonPath('data.stroke_allowed', true);
    $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $a, 'image' => $png, 'read_confirmed' => true], $h)->assertOk()->assertJsonPath('data.method', 'stroke');
    expect(wappAs(HUAYLAS_ID, fn () => DB::selectOne('select s.method from ppe_deliveries d join signatures s on s.id = d.signature_id where d.id = ?', [$a])->method))->toBe('stroke');

    // Si el tipo de registro exige PIN, el trazo solo no alcanza.
    companyParamForTests(HUAYLAS_ID, 'fir_min_method_by_type', json_encode(['ppe_deliveries' => 'pin']), 'json');
    try {
        app('auth')->forgetGuards();
        $this->getJson("/api/v1/me/worker/items/ppe/{$b}", $h)->assertOk()->assertJsonPath('data.stroke_allowed', false);
        $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $b, 'image' => $png, 'read_confirmed' => true], $h)
            ->assertStatus(422)->assertJsonPath('detail', 'Este registro exige firmar con contraseña o PIN.');
        $this->postJson('/api/v1/me/worker/sign', ['kind' => 'ppe', 'id' => $b, 'image' => $png, 'pin' => '264817', 'read_confirmed' => true], $h)->assertOk()->assertJsonPath('data.method', 'pin');
    } finally {
        wappAs(HUAYLAS_ID, fn () => DB::update("update legal_parameters set deleted_at = now() where company_id = ? and key = 'fir_min_method_by_type' and deleted_at is null", [HUAYLAS_ID]));
        Cache::flush();
    }
});
