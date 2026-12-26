<?php

// ESC-NOT-03: recordatorio diario de las casillas electrónicas, registro de la revisión, pendiente con plazo y escalamiento a gerencia.
// ESC-MRL-03: aviso cuando entra en vigor un valor legal nuevo y su cierre con fecha y responsable.

use App\Core\Support\BusinessDays;
use App\Modules\DSH\Services\KpiService;
use App\Modules\MRL\ParameterChanges;
use App\Modules\NOT\Mailboxes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update feature_flags set mode = 'enabled', company_enabled = true where company_id = ? and module_code in ('ACR', 'NOT', 'MRL') and deleted_at is null", [HUAYLAS_ID]);
    $this->me = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
});

afterEach(fn () => Carbon::setTestNow());

function mbNotes(string $event): array
{
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);

    return DB::select('select recipient_user_id, dismissed_at, body from notifications where company_id = ? and event_code = ? order by created_at', [HUAYLAS_ID, $event]);
}

it('reconoce los días hábiles y los feriados', function () {
    expect(BusinessDays::is(new DateTimeImmutable('2026-12-26')))->toBeFalse()   // sábado
        ->and(BusinessDays::is(new DateTimeImmutable('2026-12-28')))->toBeTrue()
        ->and(BusinessDays::is(new DateTimeImmutable('2026-12-25')))->toBeFalse()   // Navidad
        ->and(BusinessDays::before('2026-12-28'))->toBe('2026-12-24');
});

it('recuerda, registra la revisión con su pendiente y escala el día que nadie revisó', function () {
    // Sin casillas configuradas no hay recordatorio ni se puede registrar.
    $this->postJson('/api/v1/not/mailbox/reviews', ['received' => false], $this->h)->assertStatus(409);
    $this->putJson('/api/v1/company-settings/electronic_mailboxes', ['value' => ['SUNAFIL', 'MTPE']], $this->h)->assertOk();
    $this->putJson('/api/v1/company-settings/mailbox_responsible_user_id', ['value' => '00000000-0000-0000-0000-000000000000'], $this->h)->assertStatus(422);
    $this->putJson('/api/v1/company-settings/mailbox_responsible_user_id', ['value' => $this->me], $this->h)->assertOk();
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    DB::update("update legal_parameters set created_at = now() - interval '30 days' where company_id = ? and key = 'electronic_mailboxes'", [HUAYLAS_ID]);
    auth()->guard()->forgetUser();

    // Día hábil: antes de la hora no avisa; después, una sola vez.
    $day = now('America/Lima')->startOfDay();
    while (! BusinessDays::is($day)) {
        $day = $day->addDay();
    }
    Mailboxes::daily(HUAYLAS_ID, [], $day->copy()->setTime(5, 0));
    expect(mbNotes(Mailboxes::REVIEW))->toHaveCount(0);
    Mailboxes::daily(HUAYLAS_ID, [], $day->copy()->setTime(8, 0));
    Mailboxes::daily(HUAYLAS_ID, [], $day->copy()->setTime(9, 0));
    $n = mbNotes(Mailboxes::REVIEW);
    expect($n)->toHaveCount(1)->and($n[0]->recipient_user_id)->toBe($this->me)->and($n[0]->body)->toContain('SUNAFIL, MTPE');

    // El día anterior cerró sin revisión: llega a gerencia (o al administrador si no hay) y sale en el tablero.
    $boss = Mailboxes::members(HUAYLAS_ID, 'management') ?: Mailboxes::members(HUAYLAS_ID, 'account_admin');
    expect(mbNotes(Mailboxes::MISSED))->toHaveCount(count($boss));
    expect(array_column((new KpiService)->alerts(), 'text'))->toContain('día hábil sin revisar las casillas electrónicas');

    // Registrar: con documento exige la casilla y el nombre; con plazo crea el pendiente a nombre de quien revisó.
    $this->postJson('/api/v1/not/mailbox/reviews', ['received' => true], $this->h)->assertStatus(422)->assertJsonValidationErrors(['mailbox', 'document']);
    $due = now('America/Lima')->addDays(5)->format('Y-m-d');
    $id = $this->postJson('/api/v1/not/mailbox/reviews', ['received' => true, 'mailbox' => 'SUNAFIL', 'document' => 'Requerimiento 123', 'due_on' => $due], $this->h)->assertCreated()->json('data.action_id');
    $d = $this->getJson('/api/v1/not/mailbox', $this->h)->assertOk()->json('data');
    expect($d['today'])->not->toBeNull()->and($d['history'][0])->toMatchArray(['document' => 'Requerimiento 123', 'due_on' => $due, 'action_id' => $id]);
    DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
    $a = DB::selectOne('select due_on, responsible_user_id, status from corrective_actions where id = ?', [$id]);
    expect([$a->due_on, $a->responsible_user_id, $a->status])->toBe([$due, $this->me, 'open'])
        ->and(array_filter(array_column(mbNotes(Mailboxes::REVIEW), 'dismissed_at'), 'is_null'))->toBe([])
        ->and(array_column((new KpiService)->alerts(), 'text'))->not->toContain('día hábil sin revisar las casillas electrónicas');
});

it('avisa el cambio de un valor legal al regir y lo cierra con responsable', function () {
    $db = DB::connection('platform');
    $p = $db->selectOne("select id, key, value from legal_parameters where company_id is null and deleted_at is null and valid_to is null and legal_reference is not null and value_type in ('integer', 'number', 'decimal') and valid_from < current_date - 1 order by key limit 1");
    $db->beginTransaction();
    try {
        $db->update('update legal_parameters set valid_to = current_date - 1 where id = ?', [$p->id]);
        $new = $db->selectOne("insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_norm_id, legal_reference, source, valid_from, to_confirm)
                               select null, key, '987', value_type, unit, description, legal_norm_id, legal_reference, 'panel', (now() at time zone 'America/Lima')::date, true from legal_parameters where id = ? returning id", [$p->id])->id;
        $db->commit();
        auth()->guard()->forgetUser();
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
        ParameterChanges::daily(HUAYLAS_ID);
        ParameterChanges::daily(HUAYLAS_ID);
        $mine = DB::select("select body, dismissed_at from notifications where event_code = 'mrl.parameter_changed' and subject_id = ? and recipient_user_id = ?", [$new, $this->me]);
        expect($mine)->toHaveCount(1)->and($mine[0]->body)->toContain('987')->toContain($p->value);

        $row = collect($this->getJson('/api/v1/mrl/news', $this->h)->assertOk()->json('data.parameters'))->firstWhere('id', $new);
        expect($row)->toMatchArray(['before' => $p->value, 'value' => '987', 'reviewed_at' => null, 'to_confirm' => true]);
        $this->postJson("/api/v1/mrl/parameters/{$new}/reviewed", ['note' => 'Actualicé la matriz'], $this->h)->assertOk();
        $this->postJson("/api/v1/mrl/parameters/{$new}/reviewed", [], $this->h)->assertStatus(409);
        $row = collect($this->getJson('/api/v1/mrl/news', $this->h)->json('data.parameters'))->firstWhere('id', $new);
        expect($row['reviewed_at'])->not->toBeNull()->and($row['reviewed_by'])->not->toBeNull();
        DB::select("select set_config('app.company_id', ?, false)", [HUAYLAS_ID]);
        expect(DB::selectOne("select count(*) as n from notifications where event_code = 'mrl.parameter_changed' and subject_id = ? and dismissed_at is null", [$new])->n)->toBe(0);
    } finally {
        if (isset($new)) {
            $db->delete('delete from legal_parameters where id = ?', [$new]);
        }
        $db->update('update legal_parameters set valid_to = null where id = ?', [$p->id]);
    }
});
