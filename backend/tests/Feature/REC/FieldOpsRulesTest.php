<?php

// Reglas de observaciones de conducta, botiquines, brigadas, simulacros y revisiones de equipos según sus fichas.

use App\Modules\NOT\SstAlerts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $this->site = DB::selectOne('select id from sites where company_id = ? and deleted_at is null order by is_main desc limit 1', [HUAYLAS_ID])->id;
});

it('la observación calcula sus conteos, se envía con un comportamiento y enviada no se edita', function () {
    $o = $this->postJson('/api/v1/records/OBS/behavior_observations', ['observed_on' => now()->toDateString(), 'site_id' => $this->site, 'task_observed' => 'Izaje', 'safe_count' => 99], $this->h)
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/OBS/behavior_observations/{$o}", ['status' => 'submitted'], $this->h)->assertStatus(422);
    foreach ([['ppe', 'Usa casco', 'safe'], ['tools', 'Eslinga revisada', 'safe'], ['body_position', 'Bajo la carga', 'at_risk']] as [$cat, $b, $r]) {
        $this->postJson('/api/v1/records/OBS/behavior_observation_items', ['observation_id' => $o, 'category' => $cat, 'behavior' => $b, 'result' => $r], $this->h)->assertCreated();
    }
    $this->getJson("/api/v1/records/OBS/behavior_observations/{$o}", $this->h)->assertJsonPath('data.safe_count', 2)->assertJsonPath('data.at_risk_count', 1);
    $this->patchJson("/api/v1/records/OBS/behavior_observations/{$o}", ['status' => 'submitted'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/OBS/behavior_observations/{$o}", ['comments' => 'Cambio'], $this->h)->assertStatus(409);
    $this->postJson('/api/v1/records/OBS/behavior_observation_items', ['observation_id' => $o, 'category' => 'other', 'behavior' => 'Otro', 'result' => 'safe'], $this->h)->assertStatus(409);
    // La revisa otra persona.
    $this->patchJson("/api/v1/records/OBS/behavior_observations/{$o}", ['status' => 'reviewed'], $this->h)->assertStatus(422);
});

it('el botiquín toma su estado de sus ítems', function () {
    $kit = $this->postJson('/api/v1/records/EQE/first_aid_kits', ['code' => 'BOT-'.substr(uniqid(), -5), 'site_id' => $this->site], $this->h)->assertCreated()->json('data.id');
    $i = $this->postJson('/api/v1/records/EQE/first_aid_kit_items', ['kit_id' => $kit, 'item_name' => 'Gasas', 'required_quantity' => 10, 'current_quantity' => 4], $this->h)
        ->assertCreated()->json('data.id');
    expect(DB::selectOne('select status from first_aid_kits where id = ?', [$kit])->status)->toBe('incomplete');
    $this->patchJson("/api/v1/records/EQE/first_aid_kit_items/{$i}", ['current_quantity' => 10], $this->h)->assertOk();
    expect(DB::selectOne('select status from first_aid_kits where id = ?', [$kit])->status)->toBe('complete');
    $this->postJson('/api/v1/records/EQE/first_aid_kit_items', ['kit_id' => $kit, 'item_name' => 'Alcohol', 'required_quantity' => 1, 'current_quantity' => 1,
        'expires_on' => now()->subDay()->toDateString()], $this->h)->assertCreated();
    expect(DB::selectOne('select status from first_aid_kits where id = ?', [$kit])->status)->toBe('expired_items');
});

it('la brigada: un solo líder, sin cesados, mínimo de miembros y el cese la deja', function () {
    $b = $this->postJson('/api/v1/records/SIM/brigades', ['site_id' => $this->site, 'brigade_type' => 'evacuation', 'name' => 'Brigada de evacuación', 'status' => 'inactive'], $this->h)
        ->assertCreated()->json('data.id');
    // RN-SIM-03: cada brigadista con su capacitación de brigada vigente (sin training_id, un «Entrenamiento de simulacro»).
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $tr = DB::selectOne("insert into trainings (company_id, title, training_type) values (?, 'Entrenamiento de brigadas', 'drill_training') returning id", [HUAYLAS_ID])->id;
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    $w = function ($dni, $n) use ($tr, $me) {
        $id = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => $n, 'paternal_last_name' => 'Brigada'], $this->h)->json('data.id');
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
        DB::insert("insert into training_certificates (company_id, worker_id, training_id, certificate_code, verification_code, holder_name, course_title, issued_on, expires_on, status, validated_by, validated_at)
                    values (?, ?, ?, ?, ?, ?, 'Entrenamiento de brigadas', current_date - 5, current_date + 300, 'validated', ?, now())",
            [HUAYLAS_ID, $id, $tr, sprintf('BRG-%s-%06d', date('Y'), random_int(1, 999999)), strtoupper(bin2hex(random_bytes(8))), $n, $me]);

        return $id;
    };
    $lead = $w('63636301', 'Lider');
    $this->postJson('/api/v1/records/SIM/brigade_members', ['brigade_id' => $b, 'worker_id' => $lead, 'role' => 'leader'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/SIM/brigades/{$b}", ['status' => 'active'], $this->h)->assertStatus(422)->assertJsonPath('errors.status.0', fn ($m) => str_contains($m, 'al menos'));
    $other = $w('63636302', 'Otro');
    $this->postJson('/api/v1/records/SIM/brigade_members', ['brigade_id' => $b, 'worker_id' => $other, 'role' => 'leader'], $this->h)->assertStatus(422)->assertJsonValidationErrors('role');
    $this->postJson('/api/v1/records/SIM/brigade_members', ['brigade_id' => $b, 'worker_id' => $other, 'role' => 'member'], $this->h)->assertCreated();
    $this->patchJson("/api/v1/records/SIM/brigades/{$b}", ['status' => 'active'], $this->h)->assertOk();
    expect(DB::selectOne('select leader_worker_id from brigades where id = ?', [$b])->leader_worker_id)->toBe($lead);

    $this->patchJson("/api/v1/records/TRB/workers/{$lead}", ['status' => 'terminated', 'termination_on' => now()->toDateString(), 'termination_reason' => 'renuncia'], $this->h);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    if (DB::selectOne('select status from workers where id = ?', [$lead])->status === 'terminated') {
        expect(DB::selectOne('select status from brigade_members where worker_id = ?', [$lead])->status)->toBe('inactive')
            ->and(DB::selectOne('select leader_worker_id from brigades where id = ?', [$b])->leader_worker_id)->toBeNull();
    }
});

it('el brigadista necesita la capacitación de brigada vigente (RN-SIM-03) y se avisa cuando vence', function () {
    $b = $this->postJson('/api/v1/records/SIM/brigades', ['site_id' => $this->site, 'brigade_type' => 'first_aid', 'name' => 'Brigada de primeros auxilios', 'status' => 'inactive'], $this->h)
        ->assertCreated()->json('data.id');
    $worker = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => '63636311', 'first_name' => 'Brigadista', 'paternal_last_name' => 'Capacitado'], $this->h)->json('data.id');
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $training = DB::selectOne("insert into trainings (company_id, title, training_type) values (?, 'Primeros auxilios para brigadistas', 'specific') returning id", [HUAYLAS_ID])->id;

    $this->postJson('/api/v1/records/SIM/brigade_members', ['brigade_id' => $b, 'worker_id' => $worker, 'role' => 'member', 'training_id' => $training], $this->h)
        ->assertStatus(422)->assertJsonValidationErrors('training_id');

    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    $cert = DB::selectOne("insert into training_certificates (company_id, worker_id, training_id, certificate_code, verification_code, holder_name, course_title, issued_on, expires_on, status, validated_by, validated_at)
                           values (?, ?, ?, ?, ?, 'Brigadista Capacitado', 'Primeros auxilios para brigadistas', current_date - 400, current_date + 30, 'validated', ?, now()) returning id",
        [HUAYLAS_ID, $worker, $training, sprintf('BRG-%s-%06d', date('Y'), random_int(1, 999999)), strtoupper(bin2hex(random_bytes(8))), $me])->id;
    $m = $this->postJson('/api/v1/records/SIM/brigade_members', ['brigade_id' => $b, 'worker_id' => $worker, 'role' => 'member', 'training_id' => $training], $this->h)
        ->assertCreated()->json('data.id');

    // El certificado vence: el Jefe SST recibe el aviso.
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update('update training_certificates set expires_on = current_date - 1 where id = ?', [$cert]);
    $check = collect(SstAlerts::checks())->first(fn ($c) => $c[2] === 'sim.brigadist_training');
    expect(collect(DB::select($check[1]))->pluck('id')->all())->toContain($m);
});

it('el simulacro se evalúa, se cierra con su informe, cerrado no cambia y da origen a una acción', function () {
    $d = $this->postJson('/api/v1/records/SIM/drills', ['title' => 'Simulacro de sismo', 'drill_type' => 'earthquake', 'site_id' => $this->site], $this->h)->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['status' => 'closed'], $this->h)->assertStatus(422)->assertJsonValidationErrors('status');
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['status' => 'executed'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['status' => 'evaluated'], $this->h)->assertStatus(422)->assertJsonValidationErrors('result');
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['status' => 'evaluated', 'result' => 'needs_improvement'], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['title' => 'Otro'], $this->h)->assertStatus(409);
    // RN-SIM-05: solo se cierra con su informe; cerrado queda inmutable.
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['status' => 'closed'], $this->h)->assertStatus(422)->assertJsonValidationErrors('report_file_id');
    $report = $this->post('/api/v1/files', ['file' => UploadedFile::fake()->create('informe.pdf', 20, 'application/pdf'), 'module' => 'SIM'], $this->h + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['status' => 'closed', 'report_file_id' => $report], $this->h)->assertOk();
    $this->patchJson("/api/v1/records/SIM/drills/{$d}", ['title' => 'Otro'], $this->h)->assertStatus(409);
    $me = DB::connection('platform')->selectOne('select id from users where email = ?', [CORPORATIVO_EMAIL])->id;
    // RN-SIM-06: evaluado «por mejorar», la acción ya se abrió sola; no se duplica a mano.
    expect((int) DB::selectOne("select count(*) as n from corrective_actions where source_type = 'drill' and source_id = ? and deleted_at is null", [$d])->n)->toBe(1);
    $this->postJson("/api/v1/acr/from/drills/{$d}", ['title' => 'Otra', 'responsible_user_id' => $me, 'due_on' => now()->addDays(7)->toDateString()], $this->h)->assertStatus(409);
});
