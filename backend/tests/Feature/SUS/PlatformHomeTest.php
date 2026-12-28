<?php

// Inicio del panel de la plataforma: consultas por orden de espera, solicitudes, y cada rol solo con sus secciones.

use App\Core\Auth\PlatformAccess;
use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\RequirePlatformOwner;
use App\Models\User;
use App\Modules\SUS\Http\Controllers\PlatformHomeController;
use App\Modules\SUS\Services\SetupSteps;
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
        ->and($r['month'])->toHaveKeys(['active', 'new', 'gone'])->and($r['idle'])->toHaveKeys(['total', 'after_days', 'items']);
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

it('los primeros pasos dicen qué falta, se marcan solos y nunca muestran lo guardado', function () {
    $db = DB::connection('platform');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $db->update("update site_settings set contact_email = null, sales_email = null, contact_phone = null, legal_address = null, complaints_officer_name = 'Ana Ríos', complaints_officer_email = null, payment_instructions = null, privacy_email = null where singleton");
    $db->update("update plans set price_confirmed_at = null where code = 'K'");
    $db->update("update site_testimonials set status = 'withdrawn' where status = 'published' and not is_example");
    $steps = fn () => collect($this->getJson('/api/v1/internal/setup', $h)->assertOk()->json('data'))->keyBy('key');
    $s = $steps();
    expect($s->keys()->all())->toBe(array_keys(SetupSteps::STEPS))
        ->and($s['contact'])->toMatchArray(['done' => false, 'missing' => ['correo de contacto', 'correo de ventas', 'teléfono']])
        ->and($s['legal_data']['missing'])->toBe(['domicilio legal', 'nombre y correo del responsable de reclamos'])   // un responsable sin correo no recibe el reclamo
        ->and($s['prices']['missing'])->toContain($db->selectOne("select name from plans where code = 'K'")->name)
        ->and($s['whatsapp']['optional'])->toBeTrue()->and($s['mfa']['optional'])->toBeFalse();

    $db->update("update site_settings set contact_email = 'hola@example.com', sales_email = 'ventas@example.com', contact_phone = '01 555 0100', legal_address = 'Av. Secreta 123', complaints_officer_email = 'ana@example.com', payment_instructions = 'Cuenta 191-55', privacy_email = 'datos@example.com' where singleton");
    $db->update('update plans set price_reference = coalesce(price_reference, 100), price_confirmed_at = now() where is_active');
    // Un testimonio de ejemplo no cuenta como real.
    $db->insert("insert into site_testimonials (author_name, quote, status, is_example, publication_consent, approved_at) values ('Muestra', 'Texto de ejemplo', 'published', true, false, now())");
    $s = $steps();
    foreach (['contact', 'legal_data', 'payment', 'prices', 'privacy'] as $k) {
        expect($s[$k])->toMatchArray(['done' => true, 'auto' => true, 'missing' => []]);
    }
    expect($s['testimonials']['done'])->toBeFalse();
    foreach (['/api/v1/internal/setup', '/api/v1/internal/home'] as $url) {
        $body = json_encode($this->getJson($url, $h)->json($url === '/api/v1/internal/home' ? 'data.setup' : 'data'), JSON_UNESCAPED_UNICODE);
        expect($body)->not->toContain('example.com')->not->toContain('Secreta')->not->toContain('191-55')->not->toContain('555');
    }
});

it('un paso se marca y se desmarca a mano, y queda en la auditoría una sola vez', function () {
    $db = DB::connection('platform');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $db->update('update site_settings set privacy_email = null where singleton');
    $db->delete('delete from platform_setup_marks');
    $log = fn (string $a) => (int) $db->selectOne("select count(*) as n from audit_logs where action = ? and changes->>'step' = 'Correo de privacidad'", [$a])->n;
    [$m, $u] = [$log('setup_step_marked'), $log('setup_step_unmarked')];
    $row = fn ($r) => collect($r->assertOk()->json('data'))->firstWhere('key', 'privacy');
    $this->putJson('/api/v1/internal/setup/privacy', [], $h)->assertOk();
    $p = $row($this->putJson('/api/v1/internal/setup/privacy', [], $h));
    expect($p)->toMatchArray(['done' => true, 'auto' => false])->and($p['marked_by'])->not->toBeNull()->and($log('setup_step_marked'))->toBe($m + 1);
    expect($row($this->deleteJson('/api/v1/internal/setup/privacy', [], $h))['done'])->toBeFalse()->and($log('setup_step_unmarked'))->toBe($u + 1);
    $this->putJson('/api/v1/internal/setup/no_existe', [], $h)->assertNotFound();
});

it('los primeros pasos son solo del Dueño, también en el servidor', function () {
    $user = (new User)->forceFill(['is_platform_staff' => true, 'platform_role' => 'support']);
    $request = Request::create('/api/v1/internal/home');
    $request->setUserResolver(fn () => $user);
    expect(app()->call(PlatformHomeController::class, ['request' => $request])->getData(true)['data']['setup'])->toBeNull();
    foreach (['support', 'web_content'] as $role) {
        $request = Request::create('/api/v1/internal/setup');
        $request->setUserResolver(fn () => (new User)->forceFill(['is_platform_staff' => true, 'platform_role' => $role]));
        expect(fn () => app(RequirePlatformOwner::class)->handle($request, fn () => response('ok')))->toThrow(ApiProblem::class);
    }
    $this->getJson('/api/v1/internal/setup', authHeaders(tokenFor(ESENCIAL_EMAIL)))->assertForbidden();
});

it('los días sin entrar se cambian desde el panel, con límites y sin valor por empresa', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $param = fn () => collect($this->getJson('/api/v1/internal/catalogs/legal-parameters', $h)->assertOk()->json('data'))->where('key', 'sus.idle_company_days')->firstWhere('is_current', true);
    $p = $param();
    expect($p)->toMatchArray(['area' => 'platform', 'kind' => 'internal', 'platform_only' => true]);
    $body = fn ($v) => ['value' => (string) $v, 'valid_from' => now('America/Lima')->toDateString(), 'reason' => 'Prueba de cambio'];
    $url = "/api/v1/internal/catalogs/legal-parameters/{$p['id']}";
    $this->postJson("{$url}/versions", $body(0), $h)->assertStatus(422)->assertJsonValidationErrors('value');
    $this->putJson("{$url}/companies/".HUAYLAS_ID, ['value' => '5', 'reason' => 'Prueba'], $h)->assertStatus(409);
    $this->postJson("{$url}/versions", $body(21), $h)->assertSuccessful();
    expect($this->getJson('/api/v1/internal/home', $h)->json('data.idle.after_days'))->toBe(21);
});
