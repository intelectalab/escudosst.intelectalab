<?php

use App\Modules\REC\Rules\PeopleRules;
// Decisiones de seguridad aprobadas el 22/12 (grupo D):
//  - Garita sin señal: solo se acepta el código QR. La lista para operar sin señal ya no trae huellas del número del
//    fotocheck ni del DNI (datos cortos: una huella sin sal se revierte probando valores).
//  - «Prueba gratis» con un correo que ya tiene cuenta: responde igual que un registro nuevo y avisa por correo al dueño.

use App\Modules\USR\Mail\AccountInvitationMail;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
});

/** RUC 20xxxxxxxxx con dígito verificador correcto (módulo 11). */
function decisionesDRuc(): string
{
    $base = '20'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) {
        $sum += (int) $base[$i] * $w;
    }
    $check = 11 - ($sum % 11);

    return $base.($check === 10 ? 0 : ($check === 11 ? 1 : $check));
}

it('la lista sin señal de la garita solo trae la huella del QR, no la del número del fotocheck ni la del DNI', function () {
    $h = authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);
    $site = $this->postJson('/api/v1/records/TEN/sites', ['code' => 'GAR-D', 'name' => 'Sede garita grupo D'], $h)->json('data.id');
    $pt = $this->postJson('/api/v1/records/ING/access_points', ['site_id' => $site, 'code' => 'GQRD', 'name' => 'Garita grupo D', 'point_type' => 'main_gate'], $h)
        ->assertCreated()->json('data.id');
    $dni = '96969696';
    $w = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => $dni, 'first_name' => 'Rosa', 'paternal_last_name' => 'Quispe'], $h)->json('data.id');
    $type = $this->postJson('/api/v1/records/FOT/credential_types', ['code' => 'FOT-GD', 'name' => 'Fotocheck grupo D', 'validity_months' => 12, 'applies_to' => 'workers'], $h)
        ->assertCreated()->json('data.id');
    $cred = $this->postJson('/api/v1/records/FOT/credentials', ['credential_type_id' => $type, 'worker_id' => $w], $h)->assertCreated()->json('data');
    $token = PeopleRules::credentialToken(HUAYLAS_ID, $cred['credential_number']);

    $roster = $this->getJson('/api/v1/ing/gate/roster?access_point_id='.$pt, $h)->assertOk()->json('data');
    $me = collect($roster['people'])->firstWhere('name', 'Rosa Quispe');
    expect($me)->not->toBeNull()
        ->and($me['th'])->toBe(hash('sha256', strtoupper($token)))
        ->and(array_keys($me))->toEqualCanonicalizing(['th', 'name', 'company', 'ok', 'note']);

    // Ninguna huella de la lista corresponde al número del fotocheck ni al DNI de nadie.
    $json = json_encode($roster);
    expect($json)->not->toContain(hash('sha256', strtoupper($cred['credential_number'])))
        ->and($json)->not->toContain(hash('sha256', $dni))
        ->and($json)->not->toContain('"nh"');

    // Una marca encolada por una versión anterior con la huella del número del fotocheck se valida en el servidor
    // contra el número real y se registra (no se pierde el ingreso).
    $ev = ['hash' => hash('sha256', strtoupper($cred['credential_number'])), 'direction' => 'in', 'occurred_at' => now()->subMinutes(10)->toIso8601String(), 'client_id' => 'gd-'.uniqid()];
    $this->postJson('/api/v1/ing/gate/sync', ['access_point_id' => $pt, 'events' => [$ev]], $h)->assertOk()->assertJsonPath('data.synced', 1);
    // Una huella de DNI no corresponde a ningún fotocheck: queda como desconocida, no crea ingreso.
    $dniEv = ['hash' => hash('sha256', $dni), 'direction' => 'in', 'occurred_at' => now()->subMinutes(5)->toIso8601String(), 'client_id' => 'gd-'.uniqid()];
    $this->postJson('/api/v1/ing/gate/sync', ['access_point_id' => $pt, 'events' => [$dniEv]], $h)->assertOk()
        ->assertJsonPath('data.synced', 0)->assertJsonPath('data.unknown', 1);
});

it('«Prueba gratis» con un correo que ya tiene cuenta responde igual que un registro nuevo y avisa al dueño del correo', function () {
    Mail::fake();
    $form = fn (string $email) => ['ruc' => decisionesDRuc(), 'legal_name' => 'Constructora Grupo D S.A.C.', 'headcount' => 12, 'full_name' => 'Ana Grupo D',
        'email' => $email, 'accept_legal' => true];

    // Correo que ya existe (en mayúsculas, como lo escribiría alguien): la misma respuesta que un registro nuevo
    // (201 {data: {email}}, ver AccountsTest), sin crear nada.
    $existing = $form(strtoupper(ESENCIAL_EMAIL));
    $old = $this->postJson('/api/v1/public/trial', $existing)->assertCreated();
    expect(array_keys($old->json()))->toBe(['data'])
        ->and(array_keys($old->json('data')))->toBe(['email'])
        ->and($old->json('data.email'))->toBe(ESENCIAL_EMAIL)
        ->and(DB::connection('platform')->selectOne('select 1 from companies where ruc = ?', [$existing['ruc']]))->toBeNull();

    // Al dueño del correo le llega el aviso con los enlaces para entrar o recuperar la contraseña; no una invitación.
    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo(ESENCIAL_EMAIL) && $m->title === 'Alguien intentó registrarse con tu correo'
        && str_ends_with((string) $m->buttonUrl, '/login') && str_contains((string) $m->note, '/recuperar'));
    Mail::assertNotSent(AccountInvitationMail::class, fn ($m) => $m->hasTo(ESENCIAL_EMAIL));

    // El RUC se revisa igual con un correo existente: un RUC ya registrado da el mismo error que con un correo nuevo.
    $taken = DB::connection('platform')->selectOne('select ruc from companies where deleted_at is null limit 1')->ruc;
    $a = $this->postJson('/api/v1/public/trial', ['ruc' => trim($taken)] + $form('nuevo.'.bin2hex(random_bytes(3)).'@prueba.test'))->assertStatus(422)->assertJsonValidationErrors('ruc');
    $b = $this->postJson('/api/v1/public/trial', ['ruc' => trim($taken)] + $form(ESENCIAL_EMAIL))->assertStatus(422)->assertJsonValidationErrors('ruc');
    // Mismo cuerpo salvo el trace_id, que es propio de cada petición.
    expect(Arr::except($b->json(), 'trace_id'))->toBe(Arr::except($a->json(), 'trace_id'));
});
