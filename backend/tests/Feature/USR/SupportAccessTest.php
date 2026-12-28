<?php

// Accesos de soporte (docs/05 §4.6): solicitud, autorización del administrador de cuenta,
// entrada en solo lectura sin módulos médicos, y revocación.

use App\Modules\USR\Mail\AccountInvitationMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $this->started = DB::connection('platform')->selectOne("select now() - interval '1 second' as t")->t;
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $db = DB::connection('platform');
    $db->update('update support_access_grants set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
    $db->update('update subscriptions set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
    $db->update('update companies set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
    $db->update('update accounts set deleted_at = now() where created_at >= ? and deleted_at is null', [$this->started]);
    $db->update("update users set deleted_at = now() where created_at >= ? and email like '%@soporte.test' and deleted_at is null", [$this->started]);
});

/** Crea una empresa en prueba con su administrador de cuenta ya activo (contraseña demo) y devuelve [companyId, email]. */
function companyWithAdmin(): array
{
    Mail::fake();
    $email = 'admin.'.bin2hex(random_bytes(4)).'@soporte.test';
    $base = '20'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) {
        $sum += (int) $base[$i] * $w;
    }
    $c = 11 - ($sum % 11);
    $ruc = $base.($c === 10 ? 0 : ($c === 11 ? 1 : $c));

    $res = test()->postJson('/api/v1/internal/accounts', [
        'account_type' => 'direct', 'ruc' => $ruc, 'legal_name' => 'Empresa Soporte S.A.C.', 'headcount' => 30,
        'start' => 'trial', 'billing_period' => 'monthly', 'admin_name' => 'Ana Admin', 'admin_email' => $email,
    ], authHeaders(tokenFor(ADMIN_EMAIL)))->assertCreated();

    $url = null;
    Mail::assertSent(AccountInvitationMail::class, function ($m) use (&$url) {
        $url = $m->url;

        return true;
    });
    test()->postJson('/api/v1/auth/invitations/'.basename($url).'/accept', ['password' => DEMO_PASSWORD, 'password_confirmation' => DEMO_PASSWORD])->assertOk();

    return [$res->json('data.company_id'), $email];
}

it('soporte pide acceso, el administrador lo autoriza y soporte entra solo en lectura y sin módulos médicos', function () {
    [$companyId, $adminEmail] = companyWithAdmin();
    $staff = fn () => authHeaders(tokenFor(ADMIN_EMAIL));

    // Sin autorización, soporte no tiene acceso a la empresa.
    expect(collect($this->getJson('/api/v1/me/companies', $staff())->json('data'))->pluck('company_id'))->not->toContain($companyId);

    $this->postJson('/api/v1/internal/support-access', ['company_id' => $companyId, 'reason' => 'corto', 'hours' => 8], $staff())->assertStatus(422);
    $grantId = $this->postJson('/api/v1/internal/support-access', [
        'company_id' => $companyId, 'reason' => 'Revisar un error al cargar trabajadores', 'ticket_reference' => 'TCK-101', 'hours' => 8,
    ], $staff())->assertCreated()->json('data.id');

    // No se duplica la solicitud.
    $this->postJson('/api/v1/internal/support-access', ['company_id' => $companyId, 'reason' => 'Revisar otra cosa distinta', 'hours' => 2], $staff())->assertStatus(422);

    // El administrador de cuenta la ve (con quién la pide) y la autoriza.
    $admin = fn () => authHeaders(tokenFor($adminEmail), $companyId);
    $list = $this->getJson('/api/v1/account/support-access', $admin())->assertOk();
    expect($list->json('data.0.status'))->toBe('requested')
        ->and($list->json('data.0.support_name'))->toBe('Equipo EscudoSST')
        ->and($list->json('can_manage'))->toBeTrue();
    $this->postJson("/api/v1/account/support-access/{$grantId}/approve", [], $admin())->assertNoContent();

    // Soporte ya ve la empresa y entra solo en lectura, sin módulos médicos.
    expect(collect($this->getJson('/api/v1/me/companies', $staff())->json('data'))->pluck('company_id'))->toContain($companyId);
    $perms = $this->getJson('/api/v1/me/permissions', authHeaders(tokenFor(ADMIN_EMAIL), $companyId))->assertOk()->json('data');
    expect($perms)->not->toBeEmpty()
        ->and(collect($perms)->every(fn ($p) => str_ends_with($p, '.read')))->toBeTrue()
        ->and(collect($perms)->contains(fn ($p) => str_starts_with($p, 'emo.') || str_starts_with($p, 'vmd.')))->toBeFalse();
    $modules = collect($this->getJson('/api/v1/me/modules', authHeaders(tokenFor(ADMIN_EMAIL), $companyId))->json('data'))->keyBy('code');
    expect($modules['IPC']['role_can_use'])->toBeTrue()
        ->and($modules['EMO']['role_can_use'])->toBeFalse();

    // El administrador revoca: soporte pierde el acceso al momento.
    $this->postJson("/api/v1/account/support-access/{$grantId}/revoke", [], $admin())->assertNoContent();
    expect(collect($this->getJson('/api/v1/me/companies', $staff())->json('data'))->pluck('company_id'))->not->toContain($companyId);
});

it('soporte ve el accidente para ayudar, pero no la lesión, las adecuaciones ni las enfermedades de nadie', function () {
    [$companyId, $adminEmail] = companyWithAdmin();
    $admin = authHeaders(tokenFor($adminEmail), $companyId);
    $new = fn (string $table, array $data) => $this->postJson("/api/v1/records/{$table}", $data, $admin)->assertCreated()->json('data.id');
    $site = $new('TEN/sites', ['code' => 'SOP-1', 'name' => 'Planta Soporte', 'address' => 'Av. Uno 1', 'department' => 'Lima', 'province' => 'Lima', 'district' => 'Ate']);
    $worker = $new('TRB/workers', ['document_type' => 'DNI', 'document_number' => '60606077', 'first_name' => 'Rubén', 'paternal_last_name' => 'Reservado', 'maternal_last_name' => 'Soto',
        'sex' => 'M', 'nationality' => 'PE', 'birth_on' => '1990-05-20', 'hire_on' => now('America/Lima')->subYears(2)->toDateString()]);
    $event = fn (string $type, string $text, array $more = []) => $new('ACC/sst_events', $more + ['event_type' => $type, 'site_id' => $site, 'occurred_at' => now('America/Lima')->subHours(3)->toIso8601String(), 'description' => $text, 'exact_location' => 'Torre B']);
    $accident = $event('minor_accident', 'Cayó desde el andamio del segundo nivel');
    $disease = $event('occupational_disease', 'Pérdida de audición por ruido', ['diagnosed_on' => now('America/Lima')->toDateString()]);
    $person = $new('ACC/event_people', ['event_id' => $accident, 'worker_id' => $worker, 'person_role' => 'injured', 'body_part' => 'Tobillo reservado', 'injury_type' => 'Esguince', 'injury_agent' => 'Andamio']);

    $grantId = $this->postJson('/api/v1/internal/support-access', ['company_id' => $companyId, 'reason' => 'Revisar un error en accidentes', 'hours' => 2], authHeaders(tokenFor(ADMIN_EMAIL)))->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/account/support-access/{$grantId}/approve", [], $admin)->assertNoContent();
    $h = authHeaders(tokenFor(ADMIN_EMAIL), $companyId);

    $perms = collect($this->getJson('/api/v1/me/permissions', $h)->assertOk()->json('data'));
    expect($perms)->toContain('acc.sst_events.read')->not->toContain('acc.event_people.read')
        ->and($perms->contains(fn ($p) => str_starts_with($p, 'vul.')))->toBeFalse();
    $this->getJson("/api/v1/records/ACC/sst_events/{$accident}", $h)->assertOk()->assertJsonPath('data.disability_type', null);
    $this->getJson('/api/v1/records/ACC/event_people', $h)->assertForbidden();
    $this->getJson("/api/v1/records/ACC/event_people/{$person}", $h)->assertForbidden();
    $this->getJson('/api/v1/records/VUL/work_adjustments', $h)->assertForbidden();
    $this->getJson("/api/v1/records/ACC/sst_events/{$disease}", $h)->assertNotFound();
    expect(collect($this->getJson('/api/v1/records/ACC/sst_events', $h)->assertOk()->json('data'))->pluck('id'))->toContain($accident)->not->toContain($disease);

    // Registros obligatorios: el de accidentes sale sin la persona ni su lesión; los de aptitud y enfermedades no se abren.
    $types = collect($this->getJson('/api/v1/reg/types', $h)->assertOk()->json('data'))->pluck('type');
    expect($types)->toContain('accidents')->not->toContain('emo', 'occupational_diseases');
    $range = '?from='.now()->subDays(5)->toDateString().'&to='.now()->addDay()->toDateString();
    $support = json_encode($this->getJson("/api/v1/reg/accidents/preview{$range}", $h)->assertOk()->json('data'), JSON_UNESCAPED_UNICODE);
    expect($support)->toContain('Cayó desde el andamio', 'No visible para soporte')->not->toContain('Tobillo reservado', 'Reservado, ');
    $this->getJson("/api/v1/reg/emo/preview{$range}", $h)->assertNotFound();

    // Bitácora de la empresa: sin los cambios de la persona lesionada.
    $audit = json_encode($this->getJson('/api/v1/company/audit?per_page=100', $h)->assertOk()->json('data'), JSON_UNESCAPED_UNICODE);
    expect($audit)->toContain('sst_events')->not->toContain('Tobillo reservado', 'event_people');

    // La empresa lo sigue viendo todo.
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/records/ACC/event_people/{$person}", $admin)->assertOk()->assertJsonPath('data.body_part', 'Tobillo reservado');
    $this->getJson("/api/v1/records/ACC/sst_events/{$disease}", $admin)->assertOk();
    expect(json_encode($this->getJson("/api/v1/reg/accidents/preview{$range}", $admin)->json('data'), JSON_UNESCAPED_UNICODE))->toContain('Tobillo reservado');
});

it('solo el administrador de cuenta decide; el Jefe SST solo mira', function () {
    $sst = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $this->getJson('/api/v1/account/support-access', $sst)->assertOk()->assertJsonPath('can_manage', false);
    $this->postJson('/api/v1/account/support-access/'.Str::uuid().'/approve', [], $sst)->assertStatus(403);
    $this->getJson('/api/v1/internal/support-access', authHeaders(tokenFor(PROFESIONAL_EMAIL)))->assertStatus(403);
});

it('no se puede pedir acceso a una empresa sin administrador de cuenta', function () {
    $this->postJson('/api/v1/internal/support-access', [
        'company_id' => ANDINAS_ID, 'reason' => 'Revisar un problema del cliente', 'hours' => 2,
    ], authHeaders(tokenFor(ADMIN_EMAIL)))->assertStatus(422)->assertJsonPath('errors.company_id.0', 'Esta empresa no tiene un administrador de cuenta activo que pueda autorizar el acceso.');
});
