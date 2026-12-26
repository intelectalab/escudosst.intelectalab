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

it('dice qué falta completar antes de salir en vivo y lo marca al llenarlo', function () {
    $db = DB::connection('platform');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $db->update('update site_settings set contact_phone = null, contact_email = null where singleton');
    $db->update("update site_testimonials set status = 'withdrawn' where status = 'published' and not is_example");
    $db->update("update plans set price_confirmed_at = null where code = 'K'");
    $setup = fn () => collect($this->getJson('/api/v1/internal/home', $h)->assertOk()->json('data.setup'))->keyBy('key');
    expect($setup()->map(fn ($x) => $x['done'])->all())->toMatchArray(['phone' => false, 'email' => false, 'price' => false, 'testimonials' => false]);

    $db->update("update site_settings set legal_address = null, complaints_officer_name = 'Ana Ríos', complaints_officer_email = null, payment_instructions = 'Cuenta 1' where singleton");
    // Un responsable sin correo todavía no sirve: el reclamo no llegaría a nadie. Los datos de pago no viajan al inicio.
    expect($setup()['complaints'])->toMatchArray(['done' => false, 'value' => null])->and($setup()['legal_address']['done'])->toBeFalse()
        ->and($setup()['payment'])->toMatchArray(['done' => true, 'value' => 'Escritos'])->and($setup()->keys()->all())->toContain('captcha', 'whatsapp', 'privacy', 'sales', 'support');

    $db->update("update site_settings set contact_phone = '01 555 0100', contact_email = 'hola@example.com' where singleton");
    // Un testimonio de ejemplo no cuenta como real.
    $db->insert("insert into site_testimonials (author_name, quote, status, is_example, publication_consent, approved_at) values ('Muestra', 'Texto de ejemplo', 'published', true, false, now())");
    expect($setup()['testimonials']['done'])->toBeFalse();
    $db->insert("insert into site_testimonials (author_name, quote, status, publication_consent, approved_at) values ('Rosa P.', 'Nos ayuda cada día', 'published', true, now())");
    $plan = collect($this->getJson('/api/v1/internal/plans', $h)->json('data.plans') ?? $this->getJson('/api/v1/internal/plans', $h)->json('plans'))->firstWhere('code', 'K');
    $this->patchJson('/api/v1/internal/plans/K', ['name' => $plan['name'], 'price_reference' => 4000, 'billing_periods' => ['monthly'], 'is_public' => true, 'is_active' => true, 'limits' => $plan['limits']], $h)->assertNoContent();
    $s = $setup();
    expect($s['phone'])->toMatchArray(['done' => true, 'value' => '01 555 0100'])->and($s['email']['done'])->toBeTrue()
        ->and($s['price'])->toMatchArray(['done' => true, 'value' => '4000.00'])->and($s['testimonials'])->toMatchArray(['done' => true, 'value' => '1']);
});

it('no muestra lo que falta completar a quien no lo puede cambiar', function () {
    $user = (new User)->forceFill(['is_platform_staff' => true, 'platform_role' => 'support']);
    $request = Request::create('/api/v1/internal/home');
    $request->setUserResolver(fn () => $user);
    expect(app()->call(PlatformHomeController::class, ['request' => $request])->getData(true)['data']['setup'])->toBe([]);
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
