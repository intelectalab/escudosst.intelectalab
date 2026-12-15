<?php

// Fin de la conservación de una empresa cancelada (decisión del 15/12/2026: anonimizar y conservar): aviso 30 días
// antes, el Dueño puede postergar, y vencida se borran los datos personales y quedan los registros (firmas, bitácora,
// archivos con plazo legal y base médica no se tocan).

use App\Modules\SUS\Services\RenewalService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Mail::fake();
    DB::connection('platform')->beginTransaction();
    $this->db = DB::connection('platform');
    $this->db->update("update subscriptions set status = 'cancelled' where company_id = ? and deleted_at is null", [AGRO_ID]);
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function agroCount(string $sql): int
{
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $n = (int) DB::selectOne($sql, [AGRO_ID])->n;
    DB::select("select set_config('app.company_id', '', false)");

    return $n;
}

it('avisa 30 días antes, el Dueño posterga y vencida anonimiza sin tocar firmas ni archivos con plazo legal', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    DB::insert("insert into workers (company_id, document_type, document_number, document_number_hash, first_name, paternal_last_name, personal_email, phone_e164, document_last4, employment_type, status)
                values (?, 'DNI', ?, decode(md5(random()::text), 'hex'), 'Rosa', 'Quispe', 'rosa@correo.pe', '+51987654321', '4321', 'own', 'active')", [AGRO_ID, Crypt::encryptString('44444321')]);
    DB::select("select set_config('app.company_id', '', false)");
    $this->getJson('/api/v1/internal/companies/'.AGRO_ID.'/retention', $h)->assertOk()->assertJsonPath('data.preview', null);

    // Vence en 10 días: sale el aviso, todavía no se borra nada.
    $this->db->update('update companies set data_retention_until = current_date + 10, retention_notice_at = null, anonymized_at = null where id = ?', [AGRO_ID]);
    $r = app(RenewalService::class)->run();
    expect($r['retention_notices'])->toBe(1)->and($r['anonymized'])->toBe(0)
        ->and($this->db->selectOne('select retention_notice_at from companies where id = ?', [AGRO_ID])->retention_notice_at)->not->toBeNull();
    $preview = $this->getJson('/api/v1/internal/companies/'.AGRO_ID.'/retention', $h)->assertOk()->json('data.preview');
    expect($preview['workers'])->toBeGreaterThan(0);

    // El Dueño posterga: nueva fecha, se volverá a avisar.
    $this->postJson('/api/v1/internal/companies/'.AGRO_ID.'/retention/postpone', ['until' => now()->subDay()->toDateString(), 'reason' => 'Pidió más tiempo'], $h)->assertStatus(422);
    $this->postJson('/api/v1/internal/companies/'.AGRO_ID.'/retention/postpone', ['until' => now()->addDays(90)->toDateString(), 'reason' => 'Pidió más tiempo'], $h)->assertOk();
    $c = $this->db->selectOne('select data_retention_until, retention_notice_at from companies where id = ?', [AGRO_ID]);
    expect($c->retention_notice_at)->toBeNull()->and($c->data_retention_until)->toBe(now()->addDays(90)->toDateString())
        ->and($this->db->selectOne("select count(*) as n from audit_logs where action = 'company_retention_postponed' and entity_id = ?", [AGRO_ID])->n)->toBe(1);

    // Vencida y avisada hace más de 30 días: se anonimiza.
    $signatures = agroCount('select count(*) as n from signatures where company_id = ? and signer_name is not null');
    $this->db->update("update companies set data_retention_until = current_date - 1, retention_notice_at = now() - interval '31 days' where id = ?", [AGRO_ID]);
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    $legal = DB::selectOne("insert into files (company_id, bucket, object_key, mime_type, size_bytes, status, retention_until) values (?, 'local', 'legal/a.pdf', 'application/pdf', 10, 'available', current_date + 365) returning id", [AGRO_ID])->id;
    $free = DB::selectOne("insert into files (company_id, bucket, object_key, mime_type, size_bytes, status) values (?, 'local', 'libre/b.pdf', 'application/pdf', 10, 'available') returning id", [AGRO_ID])->id;
    DB::select("select set_config('app.company_id', '', false)");
    Storage::fake('local');
    Storage::disk('local')->put('libre/b.pdf', 'x');

    $r = app(RenewalService::class)->run();
    expect($r['anonymized'])->toBe(1)
        ->and(agroCount("select count(*) as n from workers where company_id = ? and first_name <> 'Trabajador'"))->toBe(0)
        ->and(agroCount('select count(*) as n from workers where company_id = ? and (personal_email is not null or phone_e164 is not null or document_last4 is not null)'))->toBe(0)
        ->and(agroCount("select count(*) as n from memberships where company_id = ? and status <> 'revoked'"))->toBe(0)
        ->and(agroCount('select count(*) as n from signatures where company_id = ? and signer_name is not null'))->toBe($signatures)
        ->and(Storage::disk('local')->exists('libre/b.pdf'))->toBeFalse();
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    expect(DB::selectOne('select status from files where id = ?', [$legal])->status)->toBe('available')
        ->and(DB::selectOne('select status from files where id = ?', [$free])->status)->toBe('deleted');
    DB::select("select set_config('app.company_id', '', false)");
    expect($this->db->selectOne('select anonymized_at from companies where id = ?', [AGRO_ID])->anonymized_at)->not->toBeNull()
        ->and($this->db->selectOne('select count(*) as n from users where email = ?', [ESENCIAL_EMAIL])->n)->toBe(0)
        ->and($this->db->selectOne("select count(*) as n from audit_logs where action = 'company_anonymized' and entity_id = ?", [AGRO_ID])->n)->toBe(1);

    // Una segunda corrida no repite nada.
    expect(app(RenewalService::class)->run()['anonymized'])->toBe(0);
});
