<?php

// M-ACC ESC-ACC-05: ficha de notificación al MTPE con los campos y el orden de los formularios del D.S. 006-2022-TR.

use App\Core\Auth\Permissions;
use App\Core\Contracts\PdfRenderer;
use App\Modules\REC\Sat\SatForms;
use App\Modules\REC\Sat\SatTables;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Permissions::flush();
});

afterEach(function () {
    DB::select("select set_config('app.company_id', '', false)");
});

function satHeaders(): array
{
    return authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
}

function satQuery(string $sql, array $b = []): array
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $r = DB::select($sql, $b);
    DB::select("select set_config('app.company_id', '', false)");

    return $r;
}

/** Evento de prueba con su sede completa. */
function satEvent($t, string $type, array $more = []): string
{
    $h = satHeaders();
    $site = $t->postJson('/api/v1/records/TEN/sites', ['code' => 'SAT-'.substr(uniqid(), -6), 'name' => 'Planta SAT', 'address' => 'Av. Los Pinos 123',
        'department' => 'Lima', 'province' => 'Lima', 'district' => 'Ate'], $h)->assertCreated()->json('data.id');

    return $t->postJson('/api/v1/records/ACC/sst_events', $more + ['event_type' => $type, 'site_id' => $site, 'occurred_at' => now('America/Lima')->subHours(3)->toIso8601String(),
        'description' => 'El trabajador cayó desde el andamio del segundo nivel', 'exact_location' => 'Torre B, eje 4'], $h)->assertCreated()->json('data.id');
}

function satWorker(): object
{
    $id = test()->postJson('/api/v1/records/TRB/workers', ['document_type' => 'DNI', 'document_number' => '60606061', 'first_name' => 'Rubén', 'paternal_last_name' => 'Ficha', 'maternal_last_name' => 'Soto',
        'sex' => 'M', 'nationality' => 'PE', 'birth_on' => '1990-05-20', 'hire_on' => now('America/Lima')->subYears(2)->toDateString()], satHeaders())->assertCreated()->json('data.id');

    return (object) ['id' => $id, 'first_name' => 'Rubén', 'document_last4' => '6061'];
}

/** @return array<string, array<string, mixed>> campos de la respuesta por clave */
function satFields(array $data): array
{
    return collect($data['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('key')->all();
}

it('los formularios siguen la numeración publicada y sus tablas tienen todos los códigos', function () {
    $n = fn (int $form) => array_values(array_filter(array_map(fn ($f) => $f['n'], array_merge(...array_map(fn ($s) => $s['fields'], SatForms::sections($form)))), fn ($x) => $x !== '' && ! str_contains($x, '.')));
    expect($n(1))->toBe(array_map('strval', range(1, 62)))
        ->and($n(3))->toBe(array_map('strval', range(1, 75)))
        ->and($n(4))->toBe(array_map('strval', range(1, 66)))
        ->and($n(2))->toBe(array_map('strval', [...range(1, 32), 31, 32, 33, 34, 35, 36, 37]));
    // Los únicos campos numerados no obligatorios son los dos «N° de trabajadores».
    foreach ([1, 2, 3, 4] as $form) {
        $optional = array_keys(array_filter(SatForms::fields($form), fn ($f) => $f['n'] !== '' && ($f['optional'] ?? false)));
        expect($optional)->toBe(['emp_headcount', 'loc_headcount']);
        foreach (SatForms::fields($form) as $f) {
            expect(isset($f['table']) ? isset(SatTables::all()[$f['table']]) : true)->toBeTrue();
        }
    }
    expect(array_map('count', array_intersect_key(SatTables::all(), array_flip(['7', '14', '17', '18', '20']))))->toBe(['7' => 21, '14' => 36, '17' => 45, '18' => 23, '20' => 22])
        ->and(SatTables::guess('12S', 'Pacífico EPS'))->toBe('112')->and(SatTables::guess('12P', 'Rímac Seguros'))->toBe('121')
        ->and(SatTables::guess('12P', 'La Positiva Seguros'))->toBe('124')->and(SatTables::guess('12P', 'Otra aseguradora'))->toBeNull();
});

it('arma la ficha del accidente mortal con lo que hay en el sistema y lista lo que falta con su enlace', function () {
    $h = satHeaders();
    $w = satWorker();
    $id = satEvent($this, 'fatal_accident');
    // Sin la persona accidentada la ficha lo dice.
    expect($this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->assertOk()->json('data.missing.0.label'))->toBe('La persona accidentada');
    $p = $this->postJson('/api/v1/records/ACC/event_people', ['event_id' => $id, 'person_role' => 'injured', 'worker_id' => $w->id, 'injury_type' => 'Traumatismo', 'body_part' => 'Cabeza',
        'injury_agent' => 'Andamio', 'is_fatal' => true], $h)->assertCreated()->json('data.id');

    $d = $this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->assertOk()->json('data');
    $f = satFields($d);
    expect($d['form'])->toMatchArray(['number' => 1, 'presented_by' => 'employer', 'norm' => 'D.S. 006-2022-TR'])->and($d['person_id'])->toBe($p)
        ->and($f['emp_ruc']['origin'])->toBe('system')->and($f['emp_ruc']['value'])->toMatch('/^\d{11}$/')
        ->and($f['occurred_on']['value'])->toBe(now('America/Lima')->subHours(3)->toDateString())
        ->and($f['first_name']['value'])->toBe($w->first_name)->and(substr($f['doc_number']['value'], -4))->toBe($w->document_last4)->and($f['doc_type']['text'])->toBe('1 · DNI')
        ->and($f['sex']['text'])->toBe('2 · Masculino')->and($f['age']['value'])->toBeGreaterThan(15)
        ->and($f['place_district']['value'])->toBe('Ate')->and($f['place_detail']['value'])->toContain('Torre B, eje 4')
        ->and($f['injured_count']['value'])->toBe(1)
        // Ocurrió en la propia empresa: la sección IV no corresponde. Es peruano: la nacionalidad tampoco.
        ->and($f['elsewhere']['value'])->toBeFalse()->and($f['loc_ruc']['applies'])->toBeFalse()->and($f['nationality']['applies'])->toBeFalse();
    $missing = collect($d['missing'])->keyBy('key');
    expect($missing->has('civil_status'))->toBeTrue()->and($missing->has('accident_type'))->toBeTrue()->and($missing->has('emp_headcount'))->toBeFalse()->and($missing->has('loc_ruc'))->toBeFalse()
        ->and($missing['accident_type'])->toMatchArray(['n' => '18', 'section' => 'II. Datos del accidente']);
    expect($f['home_address']['home'])->toBe(['label' => 'Ficha del trabajador', 'href' => '/m/trb/'.$w->id]);
});

it('completa lo que falta, lo guarda cifrado, valida las listas y lo recuerda para la siguiente ficha de la empresa', function () {
    $h = satHeaders();
    $w = satWorker();
    $id = satEvent($this, 'fatal_accident');
    $p = $this->postJson('/api/v1/records/ACC/event_people', ['event_id' => $id, 'person_role' => 'injured', 'worker_id' => $w->id, 'injury_type' => 'Traumatismo', 'body_part' => 'Cabeza', 'injury_agent' => 'Andamio'], $h)->json('data.id');
    $url = "/api/v1/acc/events/{$id}/sat-sheet";
    $before = count($this->getJson($url, $h)->json('data.missing'));

    $d = $this->putJson($url, ['person' => $p, 'values' => ['emp_size' => '3', 'emp_type' => '1', 'emp_risk' => true, 'civil_status' => '2', 'accident_type' => '1', 'accident_subtype' => '11',
        'agent' => '3', 'agent_sub1' => '38', 'health_insurance' => '2', 'mine_name' => 'Unidad Los Andes 77']], $h)->assertOk()->json('data');
    $f = satFields($d);
    expect(count($d['missing']))->toBeLessThan($before)->and($f['emp_size']['origin'])->toBe('saved')->and($f['emp_risk']['text'])->toBe('Sí')
        ->and($f['accident_subtype']['text'])->toStartWith('11 · Caídas de personas')
        // «Andamios» no tiene un tercer nivel; con EPS se pide su nombre.
        ->and($f['agent_sub2']['applies'])->toBeFalse()->and($f['eps_name']['applies'])->toBeTrue()->and(collect($d['missing'])->pluck('key'))->toContain('eps_name');

    // En la base no se lee lo escrito; en la bitácora quedan los campos, no su contenido.
    $row = satQuery('select data_enc, employer_ruc from event_sat_sheets where event_id = ?', [$id])[0];
    expect($row->data_enc)->toStartWith('eyJpdiI6')->and($row->data_enc)->not->toContain('Andes')->and($row->employer_ruc)->toBe($f['emp_ruc']['value']);
    $log = satQuery("select changes::text as c from audit_logs where action = 'sat_sheet_saved' and entity_id = ?", [$id])[0]->c;
    expect($log)->toContain('mine_name')->not->toContain('Andes');

    // Cambiar el grupo quita el subgrupo que ya no corresponde; un subgrupo de otro grupo se rechaza.
    expect(satFields($this->putJson($url, ['person' => $p, 'values' => ['accident_type' => '9']], $h)->assertOk()->json('data'))['accident_subtype'])->toMatchArray(['value' => null, 'applies' => false]);
    $this->putJson($url, ['person' => $p, 'values' => ['accident_type' => '2', 'accident_subtype' => '11']], $h)->assertStatus(422)->assertJsonValidationErrors('accident_subtype');
    foreach ([['emp_size' => '8'], ['emp_ruc' => '20100000001'], ['civil_status' => ['1']], ['no_existe' => 'x'], ['elsewhere' => 'si'], ['mine_name' => 'Tenía diagnóstico de diabetes']] as $bad) {
        $this->putJson($url, ['person' => $p, 'values' => $bad], $h)->assertStatus(422)->assertJsonValidationErrors((string) array_key_first($bad));
    }

    // Otra ficha de la misma empresa propone lo ya respondido de la empresa, nunca lo de la persona.
    $id2 = satEvent($this, 'dangerous_incident');
    $f2 = satFields($this->getJson("/api/v1/acc/events/{$id2}/sat-sheet", $h)->assertOk()->json('data'));
    expect($f2['emp_size'])->toMatchArray(['value' => '3', 'origin' => 'suggested'])->and($f2['emp_risk']['value'])->toBeTrue()->and($f2['injured_count']['value'])->toBe(0);
    // Borrar lo escrito vuelve a la propuesta del sistema.
    $this->putJson("/api/v1/acc/events/{$id2}/sat-sheet", ['values' => ['emp_size' => '4', 'damage_amount' => '1500.5', 'incident_type' => '15']], $h)->assertOk();
    $f2 = satFields($this->putJson("/api/v1/acc/events/{$id2}/sat-sheet", ['values' => ['emp_size' => null]], $h)->assertOk()->json('data'));
    expect($f2['emp_size'])->toMatchArray(['value' => '3', 'origin' => 'suggested'])->and($f2['damage_amount']['text'])->toBe('S/ 1,500.50');
});

it('en accidentes no mortales y enfermedades deja en blanco la parte médica y no la guarda', function () {
    $h = satHeaders();
    $w = satWorker();
    $id = satEvent($this, 'disabling_accident', ['severity' => 'disabling', 'disability_type' => 'total_temporary']);
    $p = $this->postJson('/api/v1/records/ACC/event_people', ['event_id' => $id, 'person_role' => 'injured', 'worker_id' => $w->id, 'injury_type' => 'Fractura', 'body_part' => 'Mano', 'injury_agent' => 'Prensa',
        'lost_days' => 12, 'medical_attention_place' => 'Clínica San Juan'], $h)->assertCreated()->json('data.id');
    $d = $this->getJson("/api/v1/acc/events/{$id}/sat-sheet?person={$p}", $h)->assertOk()->json('data');
    $f = satFields($d);
    expect($d['form'])->toMatchArray(['number' => 3, 'presented_by' => 'medical_center'])->and($f['is_minor']['value'])->toBeFalse()->and($f['disability']['text'])->toBe('1 · Total temporal')
        ->and($f['rest_days']['value'])->toBe(12)->and($f['center_name']['value'])->toBe('Clínica San Juan')
        ->and($f['diagnosis'])->toMatchArray(['value' => null, 'private' => true, 'center' => true])
        ->and(collect($d['missing'])->pluck('key')->intersect(['diagnosis', 'center_ruc', 'body_part'])->all())->toBe([]);
    $this->putJson("/api/v1/acc/events/{$id}/sat-sheet", ['person' => $p, 'values' => ['diagnosis' => 'Fractura']], $h)->assertStatus(422)->assertJsonValidationErrors('diagnosis');
    $this->putJson("/api/v1/acc/events/{$id}/sat-sheet", ['person' => $p, 'values' => ['body_part' => '21', 'center_ruc' => '20123456789']], $h)->assertOk();

    $sick = satEvent($this, 'occupational_disease', ['diagnosed_on' => now('America/Lima')->toDateString(), 'description' => 'Exposición a ruido']);
    $this->postJson('/api/v1/records/ACC/event_people', ['event_id' => $sick, 'person_role' => 'ill', 'worker_id' => $w->id], $h)->assertCreated();
    $d = $this->getJson("/api/v1/acc/events/{$sick}/sat-sheet", $h)->assertOk()->json('data');
    $f = satFields($d);
    expect($d['form']['number'])->toBe(4)->and($f['loc_ruc']['value'])->toBe($f['emp_ruc']['value'])->and($f['dx1_cie']['private'])->toBeTrue()->and($f['diagnosed_on']['value'])->not->toBeNull()->and($f['ended_on']['applies'])->toBeFalse();
});

it('un incidente común no tiene ficha, otra empresa no la ve y quien solo mira tampoco', function () {
    $h = satHeaders();
    $id = satEvent($this, 'incident');
    $this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->assertNotFound();
    $id = satEvent($this, 'dangerous_incident');
    $this->getJson("/api/v1/acc/events/{$id}/sat-sheet?person=".fake()->uuid(), $h)->assertOk();
    $this->getJson('/api/v1/acc/events/'.fake()->uuid().'/sat-sheet', $h)->assertNotFound();
    // Otra empresa no ve el evento; quien solo consulta notificaciones (jefe de área) no abre la ficha con los datos personales.
    $this->getJson("/api/v1/acc/events/{$id}/sat-sheet", authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID))->assertNotFound();
    app('auth')->forgetGuards();
    $uid = satQuery('select id from users where email = ?', [CORPORATIVO_EMAIL])[0]->id;
    $role = satQuery("select id from roles where account_id is null and code = 'area_lead'")[0]->id;
    $before = satQuery('select id, role_id from memberships where user_id = ? and company_id = ?', [$uid, HUAYLAS_ID])[0];
    satQuery('update memberships set role_id = ? where id = ? returning id', [$role, $before->id]);
    Permissions::flush();
    $this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->assertForbidden();
    satQuery('update memberships set role_id = ? where id = ? returning id', [$before->role_id, $before->id]);
    Permissions::flush();
    // La tabla respeta el aislamiento: sin empresa activa no se ve ninguna ficha.
    $this->putJson("/api/v1/acc/events/{$id}/sat-sheet", ['values' => ['emp_size' => '1']], $h)->assertOk();
    expect(satQuery('select count(*) as n from event_sat_sheets')[0]->n)->toBeGreaterThan(0);
    expect(DB::selectOne('select count(*) as n from event_sat_sheets')->n)->toBe(0);
    // Con el evento descartado la ficha se lee pero no se cambia.
    $this->patchJson("/api/v1/records/ACC/sst_events/{$id}", ['status' => 'discarded', 'discarded_reason' => 'Registro duplicado'], $h)->assertOk();
    expect($this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->assertOk()->json('data.editable'))->toBeFalse();
    $this->putJson("/api/v1/acc/events/{$id}/sat-sheet", ['values' => ['emp_size' => '2']], $h)->assertStatus(409);
});

it('imprime la ficha en PDF y al registrar la notificación el plazo deja de correr', function () {
    $h = satHeaders();
    $id = satEvent($this, 'dangerous_incident', ['material_damage' => 'Grúa torre volcada']);
    $pdf = new class implements PdfRenderer
    {
        public string $html = '';

        public function render(string $html, array $options = []): string
        {
            $this->html = $html;

            return '%PDF-prueba';
        }

        public function name(): string
        {
            return 'prueba';
        }
    };
    app()->instance(PdfRenderer::class, $pdf);
    $r = $this->get("/api/v1/acc/events/{$id}/sat-sheet.pdf", $h)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($r->headers->get('Content-Disposition'))->toMatch('/ficha-mtpe-ACC-\d{4}-\d{4}\.pdf/')->and($pdf->html)->toContain('FORMULARIO N° 2')->toContain('Grúa torre volcada')->toContain('Falta');
    expect(satQuery("select count(*) as n from audit_logs where action = 'print' and entity_id = ?", [$id])[0]->n)->toBe(1);

    $n = $this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->json('data.notification');
    expect($n['status'])->toBe('pending')->and($n['deadline_at'])->not->toBeNull();
    $this->patchJson('/api/v1/records/ACC/event_notifications/'.$n['id'], ['status' => 'sent', 'channel' => 'sat_online', 'notification_number' => 'SAT-2026-991'], $h)->assertOk();
    $d = $this->getJson("/api/v1/acc/events/{$id}/sat-sheet", $h)->json('data');
    expect($d['notification'])->toMatchArray(['status' => 'sent', 'notification_number' => 'SAT-2026-991', 'notification_overdue' => false])->and($d['event']['status'])->not->toBe('reported');
});

it('con un trabajador de contratista el empleador es el contratista y la sección IV es esta empresa; el SCTR sale de su cobertura', function () {
    $h = satHeaders();
    $ruc = rucForTests();
    $ctr = $this->postJson('/api/v1/records/CTR/contractors', ['ruc' => $ruc, 'legal_name' => 'Contrata Ficha SAC'], $h)->assertCreated()->json('data.id');
    $cw = $this->postJson('/api/v1/records/CTR/contractor_workers', ['contractor_id' => $ctr, 'document_type' => 'CE', 'document_number' => '001234567', 'first_name' => 'Pepe', 'paternal_last_name' => 'Ríos', 'position_text' => 'Soldador'], $h)
        ->assertCreated()->json('data.id');
    $w = satWorker();
    $id = satEvent($this, 'fatal_accident', ['is_contractor_event' => true, 'contractor_id' => $ctr]);
    $person = fn (array $more) => $this->postJson('/api/v1/records/ACC/event_people', $more + ['event_id' => $id, 'person_role' => 'injured', 'injury_type' => 'Traumatismo', 'body_part' => 'Cabeza', 'injury_agent' => 'Andamio'], $h)
        ->assertCreated()->json('data.id');
    $p1 = $person(['contractor_worker_id' => $cw]);
    $p2 = $person(['worker_id' => $w->id]);

    $d = $this->getJson("/api/v1/acc/events/{$id}/sat-sheet?person={$p1}", $h)->assertOk()->json('data');
    $f = satFields($d);
    expect(count($d['people']))->toBe(2)->and($f['emp_ruc']['value'])->toBe($ruc)->and($f['emp_name']['value'])->toBe('Contrata Ficha SAC')->and($f['elsewhere']['value'])->toBeTrue()
        ->and($f['loc_ruc']['applies'])->toBeTrue()->and($f['loc_ruc']['value'])->not->toBe($ruc)->and($f['doc_type']['text'])->toBe('2 · Carné de extranjería')
        ->and($f['position']['value'])->toBe('Soldador')->and(collect($d['missing'])->pluck('key'))->toContain('nationality', 'emp_address');

    // Cada persona tiene su propia ficha; la del trabajador propio trae su SCTR.
    foreach ([['health', 'eps', 'Pacífico EPS'], ['pension', 'onp', 'ONP']] as [$kind, $type, $name]) {
        $policy = $this->postJson('/api/v1/records/SCT/sctr_policies', ['coverage_kind' => $kind, 'insurer_type' => $type, 'insurer_name' => $name, 'policy_number' => 'SAT-'.uniqid(),
            'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addYear()->toDateString()], $h)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/records/SCT/sctr_coverages', ['sctr_policy_id' => $policy, 'worker_id' => $w->id, 'covered_from' => now()->subMonth()->toDateString(), 'covered_until' => now()->addMonths(6)->toDateString()], $h);
    }
    $this->putJson("/api/v1/acc/events/{$id}/sat-sheet", ['person' => $p1, 'values' => ['civil_status' => '1']], $h)->assertOk();
    $f = satFields($this->getJson("/api/v1/acc/events/{$id}/sat-sheet?person={$p2}", $h)->assertOk()->json('data'));
    expect($f['has_sctr']['value'])->toBeTrue()->and($f['sctr_health']['value'])->not->toBeNull()->and($f['sctr_pension']['value'])->not->toBeNull()->and($f['civil_status']['value'])->toBeNull();
    $this->getJson("/api/v1/acc/events/{$id}/sat-sheet?person=".fake()->uuid(), $h)->assertNotFound();
});
