<?php

// Cuentas de prueba sin verificación en dos pasos (pedido del 16/12/2026; excepción a RN-USR-05 marcada desde la consola).

use App\Modules\USR\Services\MfaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;

it('sin la marca de prueba, la cuenta pide la verificación en dos pasos', function () {
    $id = DB::selectOne('select id from app_auth_lookup_user(?)', [ESENCIAL_EMAIL])->id;
    expect($this->postJson('/api/v1/auth/login', ['email' => ESENCIAL_EMAIL, 'password' => DEMO_PASSWORD])->json())->toMatchArray(['mfa_required' => true])
        ->and(app(MfaService::class)->isRequired($id, true))->toBeTrue();
});

it('una cuenta marcada como de prueba entra sin verificación en dos pasos', function () {
    $id = DB::selectOne('select id from app_auth_lookup_user(?)', [ESENCIAL_EMAIL])->id;
    // La marca solo la cambia la consola (conexión de la plataforma): escudo_app no puede (2026_12_23_000100). Esa conexión
    // confirma fuera de la transacción de la prueba, así que se marca ANTES de iniciar sesión (el login bloquea la fila
    // dentro de la transacción) y se quita DESPUÉS de que la prueba deshace su transacción.
    DB::connection('platform')->update('update users set mfa_exempt = true where id = ?', [$id]);
    $this->beforeApplicationDestroyed(fn () => DB::connection('platform')->update('update users set mfa_exempt = false where id = ?', [$id]));
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);

    $this->postJson('/api/v1/auth/login', ['email' => ESENCIAL_EMAIL, 'password' => DEMO_PASSWORD])
        ->assertOk()->assertJsonMissing(['mfa_required' => true])->assertJsonStructure(['token']);
    // La marca manda también sobre el personal de la plataforma (Dueño de prueba).
    expect(app(MfaService::class)->isRequired($id, true))->toBeFalse();
});

it('el comando crea un Dueño de prueba sin enviar correos, lo marca, deja bitácora y muestra el enlace de contraseña', function () {
    $db = DB::connection('platform');
    $db->beginTransaction();
    try {
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'duenio', 'email' => 'Duenio.Prueba@example.com', 'nombre' => 'Dueño de prueba'])
            ->expectsOutputToContain('No se envió ningún correo')
            ->expectsOutputToContain('/restablecer/')
            ->assertExitCode(0);
        // El comando intercepta los correos (Mail::fake): la invitación se arma pero no sale a la dirección de prueba.
        expect(Mail::getFacadeRoot())->toBeInstanceOf(MailFake::class);

        $u = $db->selectOne("select id, platform_role, is_platform_staff, mfa_exempt, status from users where email = 'duenio.prueba@example.com'");
        expect($u->platform_role)->toBe('owner')->and($u->is_platform_staff)->toBeTrue()->and($u->mfa_exempt)->toBeTrue()->and($u->status)->toBe('invited');
        expect($db->selectOne("select count(*) as n from audit_logs where action = 'test_account_mfa_exempt' and entity_id = ?", [$u->id])->n)->toBe(1);

        // Repetir con el mismo correo no crea otra cuenta; «quitar» devuelve la verificación.
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'duenio', 'email' => 'duenio.prueba@example.com', 'nombre' => 'Otro'])->assertExitCode(1);
        $this->artisan('escudo:cuenta-prueba', ['accion' => 'quitar', 'email' => 'duenio.prueba@example.com'])->assertExitCode(0);
        expect($db->selectOne('select mfa_exempt from users where id = ?', [$u->id])->mfa_exempt)->toBeFalse();
    } finally {
        $db->rollBack();
    }
});

// El alta de una empresa de prueba («empresa») usa AccountsService::create, que escribe por dos conexiones y no cabe en la
// transacción de las pruebas: se verificó a mano en local (16/12/2026).
