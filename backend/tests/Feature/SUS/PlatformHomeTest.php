<?php

// Inicio del panel de la plataforma: consultas por orden de espera, solicitudes, y cada rol solo con sus secciones.

use App\Core\Auth\PlatformAccess;
use App\Models\User;
use App\Modules\SUS\Http\Controllers\PlatformHomeController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
    PlatformAccess::flush();
});

it('ordena las consultas por espera y suma las solicitudes nuevas', function () {
    $db = DB::connection('platform');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $before = $this->getJson('/api/v1/internal/home', $h)->assertOk()->json('data');
    $user = $db->selectOne('select id from users where lower(email) = ?', [CORPORATIVO_EMAIL])->id;
    foreach ([['T-NUEVA', '1 hour'], ['T-VIEJA', '900 days']] as [$code, $ago]) {
        $db->insert("insert into support_tickets (code, company_id, user_id, topic, subject, message, created_at) values (?, ?, ?, 'question', ?, 'Mensaje de prueba', now() - ?::interval)", [$code, HUAYLAS_ID, $user, $code, $ago]);
    }
    $db->insert("insert into demo_requests (request_type, full_name, company_name, email, status, privacy_consent, headcount) values ('quote', 'Ana', 'Clínica de prueba', 'ana.prueba@example.com', 'new', true, 140)");

    $r = $this->getJson('/api/v1/internal/home', $h)->assertOk()->json('data');
    expect($r['tickets']['total'])->toBe($before['tickets']['total'] + 2)->and($r['tickets']['items'][0]['subject'])->toBe('T-VIEJA')
        ->and($r['requests']['total'])->toBe($before['requests']['total'] + 1)
        ->and($r['topics']['total'])->toBe($before['topics']['total'] + 1)
        ->and($r['month'])->toHaveKeys(['active', 'new', 'gone'])->and($r['idle'])->toHaveKeys(['total', 'items']);
});

it('un rol propio solo recibe los bloques de sus secciones', function () {
    DB::connection('platform')->insert("insert into platform_roles (code, name, permissions) values ('prueba_consultas', 'Solo consultas', '{\"tickets\":\"view\"}')");
    PlatformAccess::flush();
    // La persona vive solo en memoria: cambiar su fila chocaría con la sesión que se abre en la otra conexión.
    $user = (new User)->forceFill(['is_platform_staff' => true, 'platform_role' => 'prueba_consultas']);
    $request = Request::create('/api/v1/internal/home');
    $request->setUserResolver(fn () => $user);
    $r = app()->call(PlatformHomeController::class, ['request' => $request])->getData(true)['data'];
    expect($r['tickets'])->not->toBeNull()->and($r['requests'])->toBeNull()->and($r['late'])->toBeNull()->and($r['idle'])->toBeNull()->and($r['month'])->toBeNull()
        ->and(PlatformAccess::alwaysAllowed('api/v1/internal/home'))->toBeTrue();
});

it('no la ve un usuario de empresa', function () {
    $this->getJson('/api/v1/internal/home', authHeaders(tokenFor(ESENCIAL_EMAIL)))->assertForbidden();
});
