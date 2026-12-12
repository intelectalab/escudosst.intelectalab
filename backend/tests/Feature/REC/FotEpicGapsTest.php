<?php

// M-FOT pendientes de la épica ESCU-45: requisito que vence primero (SCR-FOT-02), texto uniforme del EMO (RN-FOT-04),
// fecha de vencimiento en la verificación en campo (criterio 6), habilitado con observación (RN-FOT-13), rotación del token
// (RN-FOT-08), aviso inmediato al pasar a no habilitado (§10), escaneos de portería en el historial (RN-FOT-07), vista previa
// sin marcar impresión (SCR-FOT-03) y reportes de la sección 11.

use App\Core\Auth\Permissions;
use App\Modules\NOT\SstAlerts;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled' where company_id = ? and module_code in ('FOT', 'ING', 'EMO', 'CAP') and deleted_at is null", [HUAYLAS_ID]);
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
});

function fotgAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        try {
            DB::select("select set_config('app.company_id', '', false)");
        } catch (Throwable) {
        }
    }
}

/** Trabajador con un tipo de fotocheck que exige «Trabajo en altura» (capacitación) y el examen médico. */
function fgSetup($t, int $graceDays = 0): array
{
    $training = fotgAs(fn () => DB::selectOne("insert into trainings (company_id, title, training_type, status) values (?, 'Trabajo en altura FG', 'specific', 'scheduled') returning id", [HUAYLAS_ID])->id);
    $w = $t->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) random_int(72000000, 72999999), 'first_name' => 'Nora', 'paternal_last_name' => 'Altura',
        'hire_on' => now('America/Lima')->toDateString()], $t->h)->assertCreated()->json('data.id');
    $type = $t->postJson('/api/v1/records/FOT/credential_types', ['code' => 'FOT-FG'.random_int(100, 999), 'name' => 'Fotocheck altura', 'validity_months' => 12, 'applies_to' => 'workers'], $t->h)
        ->assertCreated()->json('data.id');
    $t->postJson('/api/v1/records/FOT/credential_requirements', ['credential_type_id' => $type, 'requirement_type' => 'training', 'training_id' => $training, 'is_blocking' => true,
        'description' => 'Trabajo en altura', 'grace_days' => $graceDays], $t->h)->assertCreated();
    $t->postJson('/api/v1/records/FOT/credential_requirements', ['credential_type_id' => $type, 'requirement_type' => 'emo_fitness', 'is_blocking' => true,
        'description' => 'Aptitud médica vigente'], $t->h)->assertCreated();

    return [$w, $type, $training];
}

function fgCert(string $training, string $worker, string $expires): void
{
    $me = fotgAs(fn () => DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id);
    fotgAs(fn () => DB::insert("insert into training_certificates (company_id, training_id, worker_id, certificate_code, verification_code, holder_name, course_title, issued_on, expires_on, status, validated_by, validated_at)
        values (?, ?, ?, ?, ?, 'Nora Altura', 'Trabajo en altura FG', ?::date - 365, ?, 'validated', ?, now())",
        [HUAYLAS_ID, $training, $worker, 'FG-'.date('Y').'-'.random_int(100000, 999999), strtoupper(substr(sha1((string) random_int(1, PHP_INT_MAX)), 0, 20)), $expires, $expires, $me]));
}

it('dice «Examen médico ocupacional pendiente», la fecha en que venció la capacitación y el requisito que vence primero', function () {
    [$w, $type, $training] = fgSetup($this);
    fgCert($training, $w, '2026-10-01');
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    expect($cred['status'])->toBe('not_enabled')
        ->and($cred['blocking_reasons'])->toContain('Trabajo en altura (vencida el 01/10/2026)')
        ->and($cred['blocking_reasons'])->toContain('Examen médico ocupacional pendiente')
        ->and(json_encode($cred['blocking_reasons'], JSON_UNESCAPED_UNICODE))->not->toContain('Aptitud');

    // Criterio 6: en campo, el supervisor ve lo que falta con la fecha en que venció y la verificación queda registrada.
    $v = $this->postJson("/api/v1/fot/credentials/{$cred['id']}/verifications", [], $this->h)->assertCreated()->json('data');
    expect($v['result'])->toBe('not_enabled')->and($v['missing'])->toContain('Trabajo en altura (vencida el 01/10/2026)')
        ->and($v['missing'])->toContain('Examen médico ocupacional pendiente');
    expect(collect($this->getJson("/api/v1/fot/credentials/{$cred['id']}/verifications", $this->h)->json('data'))->pluck('channel'))->toContain('app_scan');

    // La revisión de requisitos de la ficha (semáforo) usa el mismo texto.
    $ev = $this->getJson("/api/v1/fot/evaluate?worker_id={$w}&credential_type_id={$type}", $this->h)->assertOk()->json('data.requirements');
    expect(collect($ev)->firstWhere('type', 'emo_fitness')['detail'])->toBe('Examen médico ocupacional pendiente');

    // Con todo vigente: habilitado y el requisito que vence primero en la lista (SCR-FOT-02).
    fgCert($training, $w, now()->addDays(200)->toDateString());
    $exam = now()->addDays(40)->toDateString();
    fotgAs(fn () => DB::insert("insert into fitness_status (company_id, worker_id, status, valid_from, valid_until, is_current) values (?, ?, 'fit', current_date, ?, true)", [HUAYLAS_ID, $w, $exam]));
    fotgAs(fn () => PeopleRules::refreshCredentialsFor([$w]));
    $row = fotgAs(fn () => DB::selectOne('select status, expires_on, first_expiring_requirement from credentials where id = ?', [$cred['id']]));
    expect($row->status)->toBe('enabled')->and($row->expires_on)->toBe($exam)
        ->and($row->first_expiring_requirement)->toBe('Examen médico ocupacional · vence el '.date('d/m/Y', strtotime($exam)));
    $list = $this->getJson('/api/v1/records/FOT/credentials?f[worker_id]='.$w, $this->h)->assertOk()->json('data.0');
    expect($list['first_expiring_requirement'])->toContain('vence el');
});

it('avisa en el momento cuando el fotocheck pasa a no habilitado (al trabajador, jefe y Jefe SST)', function () {
    [$w, $type, $training] = fgSetup($this);
    fgCert($training, $w, now()->addDays(200)->toDateString());
    fotgAs(fn () => DB::insert("insert into fitness_status (company_id, worker_id, status, valid_from, valid_until, is_current) values (?, ?, 'fit', current_date, current_date + 100, true)", [HUAYLAS_ID, $w]));
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    expect($cred['status'])->toBe('enabled');

    // Vence la aptitud: la reevaluación por evento lo bloquea y avisa sin esperar la revisión diaria.
    fotgAs(fn () => DB::update('update fitness_status set valid_from = current_date - 10, valid_until = current_date - 1 where worker_id = ?', [$w]));
    fotgAs(fn () => PeopleRules::refreshCredentialsFor([$w]));
    $n = fotgAs(fn () => DB::select("select recipient_worker_id, recipient_user_id, title from notifications where event_code = 'fot.blocked' and subject_id = ?", [$cred['id']]));
    expect(collect($n)->pluck('recipient_worker_id')->filter()->values()->all())->toBe([$w])
        ->and(collect($n)->whereNull('recipient_worker_id')->count())->toBeGreaterThan(0)
        ->and($n[0]->title)->toBe('Fotocheck no habilitado');

    // La revisión diaria no lo repite (misma llave).
    $before = count($n);
    fotgAs(fn () => app(SstAlerts::class)->forCompany(DB::connection(), HUAYLAS_ID));
    expect(fotgAs(fn () => (int) DB::selectOne("select count(*) as n from notifications where event_code = 'fot.blocked' and subject_id = ?", [$cred['id']])->n))->toBe($before);
});

it('queda «habilitado con observación» mientras dura la gracia del requisito (RN-FOT-13)', function () {
    [$w, $type] = fgSetup($this, 30);
    fotgAs(fn () => DB::insert("insert into fitness_status (company_id, worker_id, status, valid_from, valid_until, is_current) values (?, ?, 'fit', current_date, current_date + 100, true)", [HUAYLAS_ID, $w]));
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    $end = date('d/m/Y', strtotime(now('America/Lima')->toDateString().' +30 days'));
    expect($cred['status'])->toBe('enabled')->and($cred['observations'])->toBe(["Trabajo en altura: periodo de gracia hasta el {$end}"]);
    $v = $this->postJson("/api/v1/fot/credentials/{$cred['id']}/verifications", [], $this->h)->assertCreated()->json('data');
    expect($v['result'])->toBe('enabled')->and($v['label'])->toBe('Habilitado con observación')->and($v['observations'])->toHaveCount(1);
    // La página pública sigue diciendo solo HABILITADO (SCR-FOT-06).
    $pub = $this->getJson('/api/v1/public/verify/credential/'.PeopleRules::credentialToken(HUAYLAS_ID, $cred['credential_number']))->json('data');
    expect($pub['result'])->toBe('enabled')->and($pub)->not->toHaveKey('observations');
});

it('rota el token del QR: el impreso antes deja de valer y hay que reimprimir (RN-FOT-08)', function () {
    [$w, $type, $training] = fgSetup($this);
    fgCert($training, $w, now()->addDays(200)->toDateString());
    fotgAs(fn () => DB::insert("insert into fitness_status (company_id, worker_id, status, valid_from, valid_until, is_current) values (?, ?, 'fit', current_date, current_date + 100, true)", [HUAYLAS_ID, $w]));
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    $old = PeopleRules::credentialToken(HUAYLAS_ID, $cred['credential_number']);
    $print = $this->getJson("/api/v1/fot/credentials/{$cred['id']}/print", $this->h)->assertOk()->json('data');
    expect($print['verify_url'])->toEndWith($old);
    expect($this->getJson('/api/v1/public/verify/credential/'.$old)->json('data.result'))->toBe('enabled');

    $this->postJson("/api/v1/fot/credentials/{$cred['id']}/rotate-token", [], $this->h)->assertOk()->assertJsonPath('data.rotations', 1);
    $new = PeopleRules::credentialToken(HUAYLAS_ID, $cred['credential_number'], 1);
    expect($new)->not->toBe($old)
        ->and($this->getJson('/api/v1/public/verify/credential/'.$old)->json('data.result'))->toBe('not_enabled')
        ->and($this->getJson('/api/v1/public/verify/credential/'.$new)->json('data.result'))->toBe('enabled')
        ->and(fotgAs(fn () => DB::selectOne('select printed_at from credentials where id = ?', [$cred['id']])->printed_at))->toBeNull();

    // SCR-FOT-03: la vista previa (anverso/reverso) trae el QR nuevo y no cuenta como impresión.
    $prev = $this->getJson("/api/v1/fot/credentials/{$cred['id']}/print?preview=1", $this->h)->assertOk()->json('data');
    expect($prev['verify_url'])->toEndWith($new)->and($prev['token_rotation'])->toBe(1)
        ->and(fotgAs(fn () => DB::selectOne('select printed_at from credentials where id = ?', [$cred['id']])->printed_at))->toBeNull();
    // La app del trabajador también muestra el QR nuevo.
    expect(fotgAs(fn () => DB::selectOne("select encode(token_hash, 'hex') as h from credentials where id = ?", [$cred['id']])->h))->toBe(hash('sha256', $new));
});

it('el escaneo en portería queda en el historial de verificaciones del fotocheck (RN-FOT-07)', function () {
    [$w, $type] = fgSetup($this);
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated()->json('data');
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'FG-S'.random_int(10, 99), 'name' => 'Sede FG'], $this->h)->json('data.id');
    $pt = $this->postJson('/api/v1/records/ING/access_points', ['site_id' => $site, 'code' => 'FG'.random_int(10, 99), 'name' => 'Garita FG', 'point_type' => 'main_gate'], $this->h)
        ->assertCreated()->json('data.id');
    $this->postJson('/api/v1/ing/gate/scan', ['access_point_id' => $pt, 'code' => $cred['credential_number']], $this->h)->assertCreated()->assertJsonPath('data.result', 'denied');

    $hist = collect($this->getJson("/api/v1/fot/credentials/{$cred['id']}/verifications", $this->h)->assertOk()->json('data'));
    $gate = $hist->firstWhere('channel', 'access_point');
    expect($gate)->not->toBeNull()->and($gate['result'])->toBe('not_enabled')->and($gate['access_point'])->toBe('Garita FG');
    $snap = fotgAs(fn () => DB::selectOne("select response_snapshot::text as s, access_point_id from credential_verifications where credential_id = ? and channel = 'access_point'", [$cred['id']]));
    expect($snap->access_point_id)->toBe($pt)->and($snap->s)->not->toContain('dico');

    // Reporte del historial por trabajador y punto de acceso.
    $r = $this->get('/api/v1/fot/reports/verifications.xlsx?access_point_id='.$pt, $this->h)->assertOk();
    expect($r->headers->get('Content-Type'))->toContain('spreadsheetml');
});

it('reporta la habilitación por área y tipo con el requisito que falta, sin datos médicos', function () {
    [$w, $type] = fgSetup($this);
    $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $this->h)->assertCreated();
    $d = $this->getJson('/api/v1/fot/reports/enablement?credential_type_id='.$type, $this->h)->assertOk()->json('data');
    expect($d['groups'][0]['type'])->toBe('Fotocheck altura')->and($d['groups'][0]['not_enabled'])->toBe(1)
        ->and($d['not_enabled'][0]['missing'])->toContain('Examen médico ocupacional pendiente');
    $x = $this->get('/api/v1/fot/reports/enablement.xlsx', $this->h)->assertOk();
    expect($x->headers->get('Content-Type'))->toContain('spreadsheetml');
});
