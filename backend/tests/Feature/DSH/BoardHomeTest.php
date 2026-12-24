<?php

// Inicio del Comité, Gerencia, Jefe de SST y Consultora: la reunión con sus avisos y temas, las cifras del mes sin nombres, a quién
// le falta el examen y los clientes con asignación vigente.

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use App\Modules\DSH\Services\BoardHome;
use Illuminate\Support\Facades\DB;

function bhAs(callable $fn): mixed
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    try {
        return $fn();
    } finally {
        DB::select("select set_config('app.company_id', '', false)");
    }
}

function bhDay(int $days): string
{
    return now('America/Lima')->addDays($days)->toDateString();
}

function bhUser(string $email): string
{
    return DB::selectOne('select id from app_auth_lookup_user(?)', [$email])->id;
}

function bhWorker(string $name, string $site, ?string $area = null): string
{
    return bhAs(fn () => DB::selectOne("insert into workers (company_id, document_number, document_number_hash, first_name, paternal_last_name, status, current_site_id, current_area_id)
                                         values (?, 'x', decode(md5(random()::text), 'hex'), ?, 'Tablero', 'active', ?, ?) returning id", [HUAYLAS_ID, $name, $site, $area])->id);
}

/** Rol en Huaylas limitado a la sede de la prueba, para que los datos de ejemplo de la empresa no cuenten. */
function bhMember(string $role, string $site, ?string $worker = null): array
{
    bhAs(function () use ($role, $site, $worker) {
        $rid = DB::selectOne('select id from roles where account_id is null and code = ?', [$role])->id;
        $m = DB::selectOne("insert into memberships (company_id, user_id, role_id, status, accepted_at, worker_id) values (?, ?, ?, 'active', now(), ?) returning id", [HUAYLAS_ID, bhUser(PROFESIONAL_EMAIL), $rid, $worker])->id;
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
    [$this->site, $this->area] = bhAs(function () {
        $s = DB::selectOne("insert into sites (company_id, code, name) values (?, ?, 'Sede tablero') returning id", [HUAYLAS_ID, 'BH-'.random_int(1000, 999999)])->id;

        return [$s, DB::selectOne("insert into areas (company_id, site_id, code, name) values (?, ?, ?, 'Almacén') returning id", [HUAYLAS_ID, $s, 'BH-'.random_int(1000, 999999)])->id];
    });
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
    app('auth')->forgetGuards();
    Permissions::flush();
});

it('separa los temas de la agenda aunque venga en líneas, viñetas o con formato', function () {
    expect(BoardHome::topics("1. Programa 2027\n- Accidente de la cortadora\n\n• Acta de noviembre"))->toBe(['Programa 2027', 'Accidente de la cortadora', 'Acta de noviembre'])
        ->and(BoardHome::topics('<ul><li>Uno &amp; dos</li><li>Tres</li></ul>'))->toBe(['Uno & dos', 'Tres'])
        ->and(BoardHome::topics(null))->toBe([]);
});

it('el integrante del Comité ve su reunión, avisa que no puede ir y propone un tema; los demás se enteran', function () {
    $me = bhWorker('Elena', $this->site);
    $boss = bhWorker('Presidenta', $this->site);
    [$meeting, $foreign] = bhAs(function () use ($me, $boss) {
        $c = DB::selectOne("insert into committees (company_id, committee_type, name, site_id, period_start_on, period_end_on, status) values (?, 'committee', 'Comité de prueba', ?, ?, ?, 'forming') returning id", [HUAYLAS_ID, $this->site, bhDay(-10), bhDay(700)])->id;
        DB::update('update workers set user_id = ? where id = ?', [bhUser(CORPORATIVO_EMAIL), $boss]);
        foreach ([[$me, 'workers', 'member'], [$boss, 'employer', 'president']] as [$w, $side, $role]) {
            DB::insert("insert into committee_members (company_id, committee_id, worker_id, representation, member_type, role_in_committee, starts_on, status) values (?, ?, ?, ?, 'titular', ?, ?, 'active')", [HUAYLAS_ID, $c, $w, $side, $role, bhDay(-10)]);
        }
        $m = DB::selectOne("insert into committee_meetings (company_id, committee_id, meeting_type, scheduled_at, location, modality, agenda, status) values (?, ?, 'ordinary', now() + interval '3 days', 'Sala', 'in_person', ?, 'scheduled') returning id", [HUAYLAS_ID, $c, "Programa 2027\nActa anterior"])->id;
        DB::insert("insert into meeting_agreements (company_id, meeting_id, number, description, due_on, status, fulfilled_at) values (?, ?, 1, 'Señalizar', ?, 'fulfilled', now()), (?, ?, 2, 'Comprar sillas', ?, 'agreed', null)", [HUAYLAS_ID, $m, bhDay(-20), HUAYLAS_ID, $m, bhDay(-8)]);
        $c2 = DB::selectOne("insert into committees (company_id, committee_type, name, site_id, period_start_on, period_end_on, status) values (?, 'subcommittee', 'Otro comité', ?, ?, ?, 'forming') returning id", [HUAYLAS_ID, $this->site, bhDay(-5), bhDay(700)])->id;

        return [$m, DB::selectOne("insert into committee_meetings (company_id, committee_id, meeting_type, scheduled_at, status) values (?, ?, 'ordinary', now() + interval '1 day', 'scheduled') returning id", [HUAYLAS_ID, $c2])->id];
    });
    $h = bhMember('committee_member', $this->site, $me);

    $r = $this->getJson('/api/v1/dsh/home', $h)->assertOk()->json('data.role');
    expect($r['meeting']['id'])->toBe($meeting)->and($r['meeting']['topics'])->toBe(['Programa 2027', 'Acta anterior'])->and($r['meeting']['members'])->toBe(2)
        ->and($r['meeting']['can_reply'])->toBeTrue()
        ->and(array_column($r['agreements'], 'state'))->toBe(['late', 'done'])->and($r['agreements'][0]['late'])->toBe(8);

    $this->postJson("/api/v1/com/meetings/{$meeting}/absence", ['absent' => true], $h)->assertOk()->assertJsonPath('data.mine', true);
    $this->postJson("/api/v1/com/meetings/{$meeting}/absence", ['absent' => true], $h)->assertOk()->assertJsonCount(1, 'data.absent');
    $this->postJson("/api/v1/com/meetings/{$meeting}/topics", ['text' => ' '], $h)->assertStatus(422);
    $topic = $this->postJson("/api/v1/com/meetings/{$meeting}/topics", ['text' => 'Sillas <b>rotas</b>'], $h)->assertCreated()->json('data.topics.0');
    expect($topic['text'])->toBe('Sillas rotas')->and($topic['mine'])->toBeTrue();
    // La presidenta recibe un aviso por cada cosa, una sola vez.
    expect(bhAs(fn () => array_column(DB::select("select event_code from notifications where subject_id = ? and recipient_user_id = ? order by event_code", [$meeting, bhUser(CORPORATIVO_EMAIL)]), 'event_code')))->toBe(['com.meeting_absence', 'com.meeting_topic']);
    $this->deleteJson("/api/v1/com/meetings/{$meeting}/topics/{$topic['id']}", [], $h)->assertOk()->assertJsonCount(0, 'data.topics');
    $this->postJson("/api/v1/com/meetings/{$meeting}/absence", ['absent' => false], $h)->assertOk()->assertJsonPath('data.mine', false);

    // De un comité que no es el suyo no responde; con la reunión realizada, tampoco.
    $this->postJson("/api/v1/com/meetings/{$foreign}/topics", ['text' => 'Algo'], $h)->assertStatus(403);
    bhAs(fn () => DB::update("update committee_meetings set status = 'held', held_at = now() where id = ?", [$meeting]));
    $this->postJson("/api/v1/com/meetings/{$meeting}/absence", [], $h)->assertStatus(409);
});

it('Gerencia ve las cifras del mes y el área con más reportes, sin nombres, y descarga su resumen', function () {
    $w = bhWorker('Secreto', $this->site, $this->area);
    bhWorker('Otra', $this->site);
    bhAs(function () use ($w) {
        DB::insert("insert into fitness_status (company_id, worker_id, status, is_current, valid_from, valid_until) values (?, ?, 'fit', true, ?, ?)", [HUAYLAS_ID, $w, bhDay(-30), bhDay(90)]);
        for ($i = 0; $i < 3; $i++) {
            DB::insert("insert into substandard_reports (company_id, code, report_type, origin, description, reported_at, site_id, area_id, status) values (?, ?, 'unsafe_condition', 'web', 'Pasillo', now(), ?, ?, 'received')", [HUAYLAS_ID, 'BH-'.random_int(1000, 9999999), $this->site, $this->area]);
        }
    });
    $h = bhMember('management', $this->site);
    $r = $this->getJson('/api/v1/dsh/home?view=management', $h)->assertOk()->json('data.role');
    expect($r['status']['injured'])->toBe(0)->and($r['status']['year']['total'])->toBe(0)->and($r['status']['fit'])->toBe(['fit' => 1, 'total' => 2])
        ->and($r['attention'])->toBe(['area_id' => $this->area, 'area' => 'Almacén', 'count' => 3, 'total' => 3])
        ->and(json_encode($r))->not->toContain('Secreto');

    bhAs(function () use ($w) {
        $e = DB::selectOne("insert into sst_events (company_id, code, event_type, occurred_at, reported_at, description, site_id, status) values (?, ?, 'minor_accident', now(), now(), 'Corte', ?, 'reported') returning id", [HUAYLAS_ID, 'BH-'.random_int(1000, 9999999), $this->site])->id;
        DB::insert("insert into event_people (company_id, event_id, worker_id, person_role) values (?, ?, ?, 'injured')", [HUAYLAS_ID, $e, $w]);
    });
    $r = $this->getJson('/api/v1/dsh/home?view=management', $h)->json('data.role.status');
    expect($r['injured'])->toBe(1)->and($r['year'])->toBe(['total' => 1, 'fatal' => 0, 'disabling' => 0]);

    $pdf = $this->get('/api/v1/dsh/management-summary.pdf', $h)->assertOk();
    expect($pdf->headers->get('Content-Type'))->toContain('application/pdf')->and(substr($pdf->getContent(), 0, 4))->toBe('%PDF')
        ->and(preg_match_all('~/Type\s*/Page\b~', $pdf->getContent()))->toBe(1);
});

it('el Jefe de SST lee a quién le falta el examen, el reporte que espera y qué área necesita ayuda; el anónimo sigue anónimo', function () {
    $w = bhWorker('Luis', $this->site, $this->area);
    bhAs(function () use ($w) {
        DB::insert("insert into fitness_status (company_id, worker_id, status, is_current, valid_from, valid_until) values (?, ?, 'fit', true, ?, ?)", [HUAYLAS_ID, $w, bhDay(-30), bhDay(4)]);
        DB::insert("insert into substandard_reports (company_id, code, report_type, origin, description, reported_at, site_id, is_anonymous, status) values (?, ?, 'unsafe_condition', 'web', 'Cable pelado', now(), ?, true, 'received')", [HUAYLAS_ID, 'BH-'.random_int(1000, 9999999), $this->site]);
        foreach ([-2, 5] as $d) {
            DB::insert("insert into corrective_actions (company_id, code, title, source_type, status, due_on, site_id, area_id, responsible_worker_id) values (?, ?, 'Corregir', 'other', 'open', ?, ?, ?, ?)", [HUAYLAS_ID, 'BH-'.random_int(1000, 9999999), bhDay($d), $this->site, $this->area, $w]);
        }
    });
    $r = $this->getJson('/api/v1/dsh/home', bhMember('sst_manager', $this->site))->assertOk()->json('data.role');
    expect($r['due']['total'])->toBe(1)->and($r['due']['items'][0]['name'])->toContain('Luis')
        ->and($r['report']['text'])->toBe('Cable pelado')->and($r['report']['name'])->toBeNull()->and($r['report']['total'])->toBe(1)
        ->and($r['areas'][0]['name'])->toBe('Almacén')->and($r['areas'][0]['open'])->toBe(2)->and($r['areas'][0]['late'])->toBe(1)->and($r['areas'][0]['person'])->toContain('Luis');
});

it('la consultora solo ve como clientes las empresas con asignación vigente, y vuelve a su empresa activa', function () {
    $h = bhMember('consultant', $this->site);
    $this->getJson('/api/v1/dsh/clients', $h)->assertOk()->assertJsonCount(0, 'data');
    bhAs(function () {
        $account = DB::selectOne('select account_id from companies where id = ?', [HUAYLAS_ID])->account_id;
        DB::insert("insert into consultant_assignments (company_id, consultancy_account_id, consultant_user_id, starts_on, status) values (?, ?, ?, ?, 'active')", [HUAYLAS_ID, $account, bhUser(PROFESIONAL_EMAIL), bhDay(-1)]);
    });
    $rows = $this->getJson('/api/v1/dsh/clients', $h)->assertOk()->json('data');
    expect(array_column($rows, 'company_id'))->toBe([HUAYLAS_ID])->and($rows[0]['is_active'])->toBeTrue()->and($rows[0]['alerts'])->toBeArray();
});
