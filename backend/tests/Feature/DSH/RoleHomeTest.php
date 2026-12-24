<?php

// Inicio por rol (M-DSH SCR-DSH-01): cada rol recibe su bloque con registros reales, recortado por sede, sin motivo del descanso
// ni datos clínicos, y nadie recibe el bloque de otro. RN-AUL-43: la conexión con Moodle solo la ven quienes la configuran.

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

function rhAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function rhDay(int $days): string
{
    return now('America/Lima')->addDays($days)->toDateString();
}

function rhWorker(string $name, ?string $site, array $extra = []): string
{
    $doc = (string) random_int(10000000, 99999999);
    $cols = ['company_id' => HUAYLAS_ID, 'document_number' => $doc, 'first_name' => $name, 'paternal_last_name' => 'Inicio', 'status' => 'active', 'current_site_id' => $site] + $extra;

    return rhAs(fn () => DB::selectOne('insert into workers ('.implode(', ', array_keys($cols)).', document_number_hash) values ('.rtrim(str_repeat('?, ', count($cols)), ', ').", decode(md5(?), 'hex')) returning id",
        [...array_values($cols), $doc.$name])->id);
}

/** Da a la persona de prueba el rol en Huaylas, limitado a la sede, y devuelve sus cabeceras. */
function rhMember(string $role, string $site): array
{
    rhAs(function () use ($role, $site) {
        $uid = DB::selectOne('select id from app_auth_lookup_user(?)', [PROFESIONAL_EMAIL])->id;
        $rid = DB::selectOne('select id from roles where account_id is null and code = ?', [$role])->id;
        $m = DB::selectOne("insert into memberships (company_id, user_id, role_id, status, accepted_at) values (?, ?, ?, 'active', now()) returning id", [HUAYLAS_ID, $uid, $rid])->id;
        DB::insert("insert into membership_scopes (company_id, membership_id, scope_type, site_id) values (?, ?, 'site', ?)", [HUAYLAS_ID, $m, $site]);
    });
    app('auth')->forgetGuards();
    Permissions::flush();
    app()->forgetInstance(CompanyContext::class);

    return authHeaders(tokenFor(PROFESIONAL_EMAIL), HUAYLAS_ID);
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
    $this->sites = rhAs(fn () => array_map(fn ($n) => DB::selectOne('insert into sites (company_id, code, name) values (?, ?, ?) returning id',
        [HUAYLAS_ID, 'RH-'.$n.random_int(1000, 99999), 'Sede inicio '.$n])->id, [1, 2]));
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('el jefe de área ve quién puede trabajar hoy, quién no y por qué, solo de su sede', function () {
    [$mine, $other] = $this->sites;
    $ok = rhWorker('Andrea', $mine);
    $no = rhWorker('Luis', $mine);
    $away = rhWorker('Carmen', $mine);
    rhWorker('Zoila', $mine);
    rhWorker('Ajeno', $other);
    rhAs(function () use ($ok, $no, $away) {
        $free = DB::selectOne("insert into credential_types (company_id, code, name) values (?, ?, 'Libre') returning id", [HUAYLAS_ID, 'RHL-'.random_int(1000, 99999)])->id;
        $strict = DB::selectOne("insert into credential_types (company_id, code, name) values (?, ?, 'Con examen') returning id", [HUAYLAS_ID, 'RHE-'.random_int(1000, 99999)])->id;
        DB::insert("insert into credential_requirements (company_id, credential_type_id, requirement_type, description, is_blocking) values (?, ?, 'emo_fitness', 'Aptitud', true)", [HUAYLAS_ID, $strict]);
        foreach ([[$ok, $free, 'enabled'], [$no, $strict, 'not_enabled'], [$away, $free, 'enabled']] as [$w, $t, $st]) {
            DB::insert("insert into credentials (company_id, credential_type_id, worker_id, credential_number, token_hash, status, issued_at) values (?, ?, ?, ?, decode(md5(?), 'hex'), ?, now())", [HUAYLAS_ID, $t, $w, 'RH-'.substr($w, -8), $w, $st]);
        }
        DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status) values (?, ?, 'medical_leave', ?, ?, 'registered')", [HUAYLAS_ID, $away, rhDay(-1), rhDay(2)]);
    });

    $res = $this->getJson('/api/v1/dsh/home', rhMember('area_lead', $mine))->assertOk();
    expect($res->headers->get('Cache-Control'))->toContain('no-store');
    $role = $res->json('data.role');
    $by = collect($role['people']['items'])->keyBy(fn ($p) => explode(' ', $p['name'])[0]);
    expect($role['code'])->toBe('area_lead')
        ->and($role['people']['total'])->toBe(4)
        ->and($by->keys()->all())->not->toContain('Ajeno')
        ->and($by['Andrea']['state'])->toBe('ok')
        ->and($by['Luis']['state'])->toBe('no')
        ->and($by['Luis']['notes'])->toBe(['Examen médico ocupacional pendiente'])
        ->and($by['Carmen']['state'])->toBe('away')
        ->and($by['Carmen']['until'])->toBe(rhDay(2))
        ->and($by['Zoila']['state'])->toBe('unknown')
        ->and($role['people']['items'][0]['state'])->toBe('no')
        ->and($role['talk']['done'])->toBeFalse()
        ->and(json_encode($role))->not->toContain('medical_leave');
});

it('la charla de hoy cuenta cuando está cerrada', function () {
    [$mine] = $this->sites;
    rhAs(fn () => DB::insert("insert into safety_talks (company_id, topic, talk_on, site_id, status) values (?, 'Orden y limpieza', ?, ?, 'closed')", [HUAYLAS_ID, rhDay(0), $mine]));
    $talk = $this->getJson('/api/v1/dsh/home', rhMember('area_lead', $mine))->assertOk()->json('data.role.talk');
    expect($talk['done'])->toBeTrue()->and($talk['topic'])->toBe('Orden y limpieza');
});

it('el supervisor ve su recorrido del día, quién no puede entrar y los avisos sin responsable', function () {
    [$mine, $other] = $this->sites;
    $no = rhWorker('Mario', $mine);
    rhAs(function () use ($mine, $other, $no) {
        $strict = DB::selectOne("insert into credential_types (company_id, code, name) values (?, ?, 'Con examen') returning id", [HUAYLAS_ID, 'RHS-'.random_int(1000, 99999)])->id;
        DB::insert("insert into credential_requirements (company_id, credential_type_id, requirement_type, description, is_blocking) values (?, ?, 'emo_fitness', 'Aptitud', true)", [HUAYLAS_ID, $strict]);
        DB::insert("insert into credentials (company_id, credential_type_id, worker_id, credential_number, token_hash, status, issued_at) values (?, ?, ?, ?, decode(md5(?), 'hex'), 'not_enabled', now())", [HUAYLAS_ID, $strict, $no, 'RH-'.substr($no, -8), $no]);
        foreach ([[$mine, 'Arneses de hoy', 0], [$mine, 'Extintores de mañana', 1], [$other, 'Otra sede', 0]] as [$s, $t, $d]) {
            DB::insert("insert into inspections (company_id, title, inspection_type, site_id, scheduled_on, status) values (?, ?, 'planned', ?, ?, 'scheduled')", [HUAYLAS_ID, $t, $s, rhDay($d)]);
        }
        DB::insert("insert into substandard_reports (company_id, code, report_type, origin, site_id, description, occurred_at, reported_at, status)
                    select ?, 'RH-'||left(md5(random()::text), 8), 'unsafe_condition', origin, ?, 'Piso mojado', now(), now(), 'received' from (values ('web')) v(origin)", [HUAYLAS_ID, $mine]);
    });
    $role = $this->getJson('/api/v1/dsh/home', rhMember('sst_supervisor', $mine))->assertOk()->json('data.role');
    expect(array_column($role['route'], 'title'))->toBe(['Arneses de hoy'])
        ->and($role['blocked']['total'])->toBe(1)
        ->and($role['blocked']['items'][0]['note'])->toBe('Examen médico ocupacional pendiente')
        ->and($role['reports'])->toBe(['recent' => 1, 'unassigned' => 1]);
});

it('el médico y el personal de salud ven citas, resultados y por citar, sin datos clínicos', function () {
    [$mine, $other] = $this->sites;
    $cita = rhWorker('Tomás', $mine);
    $res = rhWorker('Ana', $mine);
    $sin = rhWorker('Pablo', $mine);
    $espera = rhWorker('Julia', $mine);
    $ajeno = rhWorker('Ajeno', $other);
    rhAs(function () use ($cita, $res, $espera, $ajeno, $sin) {
        $at = rhDay(0).' 08:30:00-05';
        foreach ([[$cita, 'periodic', 'scheduled', $at, null], [$res, 'pre_employment', 'result_registered', rhDay(-3).' 09:00:00-05', rhDay(-3).' 09:00:00-05'],
            [$espera, 'periodic', 'attended', rhDay(-6).' 09:00:00-05', rhDay(-6).' 09:00:00-05'], [$ajeno, 'periodic', 'scheduled', $at, null]] as [$w, $t, $st, $s, $a]) {
            DB::insert('insert into medical_exam_orders (company_id, worker_id, exam_type, status, scheduled_at, attended_at) values (?, ?, ?, ?, ?, ?)', [HUAYLAS_ID, $w, $t, $st, $s, $a]);
        }
        DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status, certificate_received) values (?, ?, 'medical_leave', ?, ?, 'registered', true)", [HUAYLAS_ID, $sin, rhDay(-2), rhDay(3)]);
    });
    $names = fn ($list) => array_map(fn ($x) => explode(' ', $x['name'])[0], $list);
    $med = rhMember('occupational_doctor', $mine);
    $d = $this->getJson('/api/v1/dsh/home', $med)->assertOk()->json('data.role');
    expect($names($d['appointments']))->toBe(['Tomás'])
        ->and($d['appointments'][0]['at'])->toBe('08:30')
        ->and($names($d['conclusions']['items']))->toBe(['Ana'])
        ->and($names($d['returns']))->toBe(['Pablo'])
        ->and($d['returns'][0]['back_on'])->toBe(rhDay(4))
        ->and($names($d['due']['items']))->toBe(['Pablo'])
        ->and(json_encode($d))->not->toContain('medical_leave');
});

it('el personal de salud ve por citar, certificados y resultados que no llegan', function () {
    [$mine] = $this->sites;
    $sin = rhWorker('Pablo', $mine);
    $espera = rhWorker('Julia', $mine);
    rhAs(function () use ($sin, $espera) {
        DB::insert("insert into medical_exam_orders (company_id, worker_id, exam_type, status, clinic_name, attended_at) values (?, ?, 'periodic', 'attended', 'Clínica Uno', ?)", [HUAYLAS_ID, $espera, rhDay(-6).' 09:00:00-05']);
        DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status, certificate_received) values (?, ?, 'medical_leave', ?, ?, 'registered', false)", [HUAYLAS_ID, $sin, rhDay(-2), rhDay(3)]);
    });
    $d = $this->getJson('/api/v1/dsh/home', rhMember('health_staff', $mine))->assertOk()->json('data.role');
    expect($d['schedule']['total'])->toBe(1)
        ->and($d['schedule']['items'][0]['id'])->toBe($sin)
        ->and($d['certificates']['items'][0]['received'])->toBeFalse()
        ->and($d['clinic']['items'][0]['days'])->toBe(6)
        ->and($d['clinic']['items'][0]['clinic'])->toBe('Clínica Uno');
});

it('Recursos Humanos ve quién empieza y qué le falta, y quién no está hoy sin el motivo', function () {
    [$mine] = $this->sites;
    $nuevo = rhWorker('Lucía', $mine, ['hire_on' => rhDay(3)]);
    rhWorker('Lejano', $mine, ['hire_on' => rhDay(40)]);
    $away = rhWorker('Carmen', $mine);
    rhAs(fn () => DB::insert("insert into absences (company_id, worker_id, absence_type, starts_on, ends_on, status) values (?, ?, 'occupational_disease', ?, ?, 'registered')", [HUAYLAS_ID, $away, rhDay(-1), rhDay(1)]));
    $h = rhMember('hr', $mine);
    $d = $this->getJson('/api/v1/dsh/home', $h)->assertOk()->json('data.role');
    expect(array_column($d['starters'], 'id'))->toBe([$nuevo])
        ->and($d['starters'][0]['missing'])->toBe(['Examen médico ocupacional pendiente', 'Emitir su fotocheck'])
        ->and($d['absent']['total'])->toBe(1)
        ->and($d['absent']['items'][0]['back_on'])->toBe(rhDay(2))
        ->and(json_encode($d))->not->toContain('occupational_disease')
        // El año anterior es historia: no lleva lo de hoy.
        ->and($this->getJson('/api/v1/dsh/home?year='.(now('America/Lima')->year - 1), $h)->assertOk()->json('data.role'))->toBeNull();
});

it('un rol sin inicio propio no recibe el bloque', function () {
    expect($this->getJson('/api/v1/dsh/home', authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID))->assertOk()->json('data.role'))->toBeNull();
});

it('la conexión con Moodle solo la tienen los roles que la configuran y el auditor en lectura (RN-AUL-43)', function () {
    $rows = collect(DB::select("select r.code, string_agg(p.action, ',' order by p.action) as acts from role_permissions rp join roles r on r.id = rp.role_id join permissions p on p.id = rp.permission_id
                                 where rp.account_id is null and r.account_id is null and p.resource = 'lms_connections' group by r.code"))->pluck('acts', 'code');
    $all = 'create,delete,read,sync,update,verify';
    expect($rows->sortKeys()->all())->toBe(['account_admin' => $all, 'consultant' => $all, 'external_auditor' => 'read', 'sst_manager' => $all]);
    $this->getJson('/api/v1/aul/admin/moodle', rhMember('hr', $this->sites[0]))->assertForbidden();
});
