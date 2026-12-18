<?php

// docs/09 §7 y M-API: API pública en /api/public/v1 con escritura de capacitaciones, sesiones y asistencias (alcance
// trainings.write), las mismas reglas que las pantallas de CAP y compatibilidad en /api/v1/ext/v1.

use App\Core\Auth\Permissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->flag = DB::connection('platform')->selectOne("select id, mode from feature_flags where company_id = ? and module_code = 'API' and deleted_at is null", [HUAYLAS_ID]);
    DB::connection('platform')->update("update feature_flags set mode = 'enabled' where company_id = ? and module_code = 'API'", [HUAYLAS_ID]);
    Permissions::flush();
});

afterEach(function () {
    if ($this->flag) {
        DB::connection('platform')->update('update feature_flags set mode = ? where id = ?', [$this->flag->mode, $this->flag->id]);
    }
    Permissions::flush();
});

/** Cliente de la API de Huaylas con esos alcances; devuelve las cabeceras para llamarla. */
function atwClient(array $scopes): array
{
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update memberships set role_id = (select id from roles where code = 'account_admin' and account_id is null limit 1)
                 where company_id = ? and user_id = (select id from app_auth_lookup_user(?))", [HUAYLAS_ID, CORPORATIVO_EMAIL]);
    Permissions::flush();
    $c = test()->postJson('/api/v1/records/API/api_clients', ['name' => 'Aula externa '.random_int(1, 99999), 'scopes' => $scopes], $h)->assertCreated()->json('data');

    return ['X-Company-Id' => HUAYLAS_ID, 'X-Api-Key' => $c['client_key'], 'X-Api-Secret' => $c['secret']];
}

it('registra capacitación, sesión y asistencia por la API pública, con el trabajador por su documento', function () {
    $ext = atwClient(['trainings.write', 'trainings.read', 'workers.write']);
    $dni = (string) random_int(60000000, 69999999);
    $worker = $this->postJson('/api/public/v1/workers', ['document_number' => $dni, 'first_name' => 'Asistente', 'paternal_last_name' => 'Api'], $ext)
        ->assertCreated()->json('data.id');

    $t = $this->postJson('/api/public/v1/trainings', ['title' => 'Trabajo en altura (API)', 'training_type' => 'specific', 'modality' => 'in_person', 'duration_minutes' => 120, 'source' => 'import'], $ext)
        ->assertCreated()->assertJsonPath('data.title', 'Trabajo en altura (API)')->assertJsonPath('data.duration_minutes', 120)->json('data');
    expect($t['row_version'])->not->toBeEmpty();

    $s = $this->postJson('/api/public/v1/training_sessions', ['training_id' => $t['id'], 'starts_at' => '2026-12-20T09:00:00-05:00', 'ends_at' => '2026-12-20T11:00:00-05:00', 'location' => 'Sala 1'], $ext)
        ->assertCreated()->assertJsonPath('data.training_id', $t['id'])->assertJsonPath('data.status', 'scheduled')->json('data');

    $a = $this->postJson('/api/public/v1/attendances', ['session_id' => $s['id'], 'document_number' => $dni, 'check_in_method' => 'list', 'hours' => 2], $ext)
        ->assertCreated()->assertJsonPath('data.worker_id', $worker)->assertJsonPath('data.attended', true)->json('data');

    // Lectura de sesiones y asistencias con trainings.read.
    expect(collect($this->getJson('/api/public/v1/training_sessions?limit=200&updated_since=2026-01-01T00:00:00Z', $ext)->assertOk()->json('data'))->pluck('id'))->toContain($s['id'])
        ->and(collect($this->getJson('/api/public/v1/attendances?limit=200&updated_since=2026-01-01T00:00:00Z', $ext)->assertOk()->json('data'))->pluck('id'))->toContain($a['id']);

    // Documento que no existe en la empresa: 422 en el campo.
    $this->postJson('/api/public/v1/attendances', ['session_id' => $s['id'], 'document_number' => '00000001'], $ext)
        ->assertStatus(422)->assertJsonPath('errors.document_number.0', 'No hay un trabajador con ese documento en la empresa.');

    // RN-CAP-16: la misma persona no puede estar en otra sesión a la misma hora.
    $s2 = $this->postJson('/api/public/v1/training_sessions', ['training_id' => $t['id'], 'starts_at' => '2026-12-20T10:00:00-05:00', 'ends_at' => '2026-12-20T12:00:00-05:00'], $ext)
        ->assertCreated()->json('data.id');
    $this->postJson('/api/public/v1/attendances', ['session_id' => $s2, 'worker_id' => $worker], $ext)->assertStatus(422)->assertJsonPath('errors.worker_id.0', fn ($m) => str_contains($m, 'misma hora'));

    // PATCH con If-Match: la versión vieja da 409; la nueva escribe y devuelve ETag.
    $ok = $this->patchJson("/api/public/v1/attendances/{$a['id']}", ['hours' => 1.5, 'session_id' => $s2], $ext + ['If-Match' => '"'.$a['row_version'].'"'])
        ->assertOk()->assertJsonPath('data.session_id', $s['id']);
    expect((float) $ok->json('data.hours'))->toBe(1.5)->and($ok->headers->get('ETag'))->toBe('"'.$ok->json('data.row_version').'"');
    $this->patchJson("/api/public/v1/attendances/{$a['id']}", ['attended' => false], $ext + ['If-Match' => $a['row_version']])->assertStatus(409);
    $this->patchJson("/api/public/v1/trainings/{$t['id']}", ['status' => 'scheduled'], $ext)->assertOk()->assertJsonPath('data.status', 'scheduled');

    // Queda en la bitácora a nombre de quien creó el cliente.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select count(*) as n from audit_logs where entity_id = ? and entity_type = 'training_attendances'", [$a['id']])->n)->toBeGreaterThan(0);
});

it('sin trainings.write no escribe; la misma Idempotency-Key no duplica; /api/v1/ext/v1 sigue funcionando', function () {
    $ro = atwClient(['workers.write', 'trainings.read']);
    $this->postJson('/api/public/v1/trainings', ['title' => 'Sin permiso'], $ro)->assertForbidden()->assertJsonPath('detail', fn ($d) => str_contains($d, 'trainings.write'));
    $this->postJson('/api/public/v1/attendances', ['session_id' => '00000000-0000-7000-8000-000000000001'], $ro)->assertForbidden();

    $ext = atwClient(['trainings.write']);
    $body = ['title' => 'Inducción general (API)', 'training_type' => 'induction', 'modality' => 'virtual'];
    $first = $this->postJson('/api/public/v1/trainings', $body, $ext + ['Idempotency-Key' => 'cap-001'])->assertCreated()->json('data.id');
    $this->postJson('/api/public/v1/trainings', $body, $ext + ['Idempotency-Key' => 'cap-001'])->assertCreated()
        ->assertHeader('Idempotent-Replay', 'true')->assertJsonPath('data.id', $first);
    $this->postJson('/api/public/v1/trainings', ['title' => 'Otra', 'training_type' => 'other'], $ext + ['Idempotency-Key' => 'cap-001'])->assertStatus(409);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    expect(DB::selectOne("select count(*) as n from trainings where title = 'Inducción general (API)' and deleted_at is null")->n)->toBe(1);

    // La llave es de cada cliente: otro cliente con la misma llave, desde la misma IP, escribe lo suyo (no recibe la respuesta del primero).
    $other = atwClient(['trainings.write']);
    $this->postJson('/api/public/v1/trainings', $body, $other + ['Idempotency-Key' => 'cap-001'])->assertCreated()
        ->assertHeaderMissing('Idempotent-Replay')->assertJsonPath('data.id', fn ($id) => $id !== $first);

    $this->postJson('/api/v1/ext/v1/trainings', ['title' => 'Por la ruta anterior', 'training_type' => 'other'], $ext)->assertCreated();
    $this->postJson('/api/public/v1/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $ext['X-Api-Key'], 'client_secret' => $ext['X-Api-Secret']], ['X-Company-Id' => HUAYLAS_ID])
        ->assertOk()->assertJsonPath('token_type', 'Bearer');
});
