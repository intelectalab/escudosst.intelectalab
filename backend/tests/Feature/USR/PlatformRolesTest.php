<?php

// Panel › Equipo de la plataforma › Roles: el Dueño crea roles propios con permisos por sección («ver» o «ver y
// cambiar») y el servidor los respeta en cada sección del panel. Dueño y Soporte son los roles base y no se tocan.
// Los roles se guardan por la conexión 'platform' (fuera de la transacción de la prueba): se borran al final.

use App\Core\Auth\PlatformAccess;
use App\Models\User;
use App\Modules\SUS\Http\Controllers\PlatformNotificationsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    PlatformAccess::flush();
});

afterEach(function () {
    DB::connection('platform')->delete("delete from platform_roles where name like 'Prueba %'");
    PlatformAccess::flush();
});

function rolesAs(string $role): void
{
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update('update users set platform_role = ? where id = ?', [$role, $admin]);
    app('auth')->forgetGuards();
    $GLOBALS['sus_tokens'] = [];
    PlatformAccess::flush();
}

it('el Dueño crea, cambia y borra roles propios; los base no se tocan', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $list = $this->getJson('/api/v1/internal/platform-roles', $h)->assertOk();
    expect(collect($list->json('data'))->pluck('code'))->toContain('owner', 'support', 'billing', 'web_content', 'sales')
        ->and(collect($list->json('sections'))->pluck('code'))->toContain('accounts', 'site_sales', 'site_content', 'site_care', 'health')->not->toContain('providers', 'site_settings', 'team');
    // Las claves y los ajustes del sitio son solo del Dueño.
    foreach (['providers', 'site_settings'] as $only) {
        $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Claves', 'permissions' => ['accounts' => 'view', $only => 'edit']], $h)
            ->assertStatus(422)->assertJsonValidationErrors('permissions');
    }

    $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Vacío', 'permissions' => ['accounts' => 'none']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
    $code = $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Cobros', 'permissions' => ['accounts' => 'view', 'billing' => 'edit']], $h)
        ->assertCreated()->json('data.code');
    expect($code)->toBe('prueba_cobros');
    $this->postJson('/api/v1/internal/platform-roles', ['name' => 'prueba cobros', 'permissions' => ['metrics' => 'view']], $h)
        ->assertStatus(422)->assertJsonValidationErrors('name');
    $this->patchJson("/api/v1/internal/platform-roles/{$code}", ['name' => 'Prueba Cobros', 'permissions' => ['accounts' => 'view', 'billing' => 'edit', 'metrics' => 'view']], $h)->assertOk();
    $this->patchJson('/api/v1/internal/platform-roles/owner', ['name' => 'Otro', 'permissions' => ['accounts' => 'view']], $h)->assertStatus(422);
    $this->deleteJson('/api/v1/internal/platform-roles/support', [], $h)->assertStatus(422);

    // Se puede asignar al invitar; un rol que no existe, no.
    $this->postJson('/api/v1/internal/team', ['full_name' => 'Ana Prueba Rol', 'email' => 'ana.rol@escudo.test', 'platform_role' => 'no_existe'], $h)
        ->assertStatus(422)->assertJsonValidationErrors('platform_role');
    $this->deleteJson("/api/v1/internal/platform-roles/{$code}", [], $h)->assertNoContent();
});

it('una persona con rol propio solo entra a sus secciones y solo cambia donde tiene «ver y cambiar»', function () {
    $owner = authHeaders(tokenFor(ADMIN_EMAIL));
    $code = $this->postJson('/api/v1/internal/platform-roles', ['name' => 'Prueba Cobranzas', 'permissions' => ['accounts' => 'view', 'billing' => 'edit']], $owner)
        ->assertCreated()->json('data.code');
    rolesAs($code);
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $any = '00000000-0000-0000-0000-000000000001';

    $me = $this->getJson('/api/v1/me', $h)->assertOk();
    expect($me->json('platform_role'))->toBe($code)->and($me->json('platform_permissions'))->toEqual(['accounts' => 'view', 'billing' => 'edit']);

    $this->getJson('/api/v1/internal/accounts', $h)->assertOk();
    $this->getJson('/api/v1/internal/billing', $h)->assertOk();
    $this->getJson('/api/v1/internal/notifications', $h)->assertOk();
    // «Ver» en cuentas: no registra pagos ni crea cuentas.
    $this->postJson("/api/v1/internal/subscriptions/{$any}/payments", [], $h)->assertForbidden()
        ->assertJsonPath('detail', 'Tu rol solo puede ver esta sección: no puede hacer cambios. Pídeselo a un Dueño.');
    $this->postJson('/api/v1/internal/accounts', [], $h)->assertForbidden();
    // «Ver y cambiar» en facturación: también exporta (lo que antes era solo del Dueño).
    $this->get('/api/v1/internal/reports/invoices.xlsx', $h)->assertOk();
    // Secciones sin acceso, el equipo y los roles.
    $this->getJson('/api/v1/internal/plans', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/site/settings', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/team', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/platform-roles', $h)->assertForbidden();
    $this->get('/api/v1/internal/reports/accounts.xlsx', $h)->assertForbidden();
});

it('cada rol entra a lo suyo y no a lo demás, también escribiendo la dirección', function (string $role, array $yes, array $no) {
    rolesAs($role);
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->getJson('/api/v1/internal/home', $h)->assertOk();
    foreach ($yes as $path) {
        $this->getJson("/api/v1/internal/{$path}", $h)->assertOk();
    }
    foreach ($no as $path) {
        $this->getJson("/api/v1/internal/{$path}", $h)->assertForbidden();
    }
    // Lo que es solo del Dueño, para nadie más.
    foreach (['team', 'platform-roles', 'providers', 'aula', 'setup', 'site/crm', 'site/legal', 'site/menu', 'site/seo'] as $path) {
        $this->getJson("/api/v1/internal/{$path}", $h)->assertForbidden();
    }
    $this->patchJson('/api/v1/internal/site/settings', ['contact_phone' => '999'], $h)->assertForbidden();
    $this->deleteJson('/api/v1/internal/site/assets/logo', [], $h)->assertForbidden();
    $this->putJson('/api/v1/internal/site/quotes/settings', [], $h)->assertForbidden();
})->with([
    'Soporte' => ['support', ['accounts', 'support-tickets', 'support-access', 'health', 'site/requests', 'site/leads', 'site/demos', 'site/complaints', 'site/help', 'site/chatbot', 'site/trust-status', 'site/success-stories', 'site/testimonials', 'site/webinars'],
        ['billing', 'plans', 'metrics', 'catalogs/holidays', 'assistant', 'audit', 'site/quotes', 'site/partners', 'site/home', 'site/pages', 'site/campaigns', 'site/newsletter', 'site/settings', 'site/faqs']],
    'Cobranzas' => ['billing', ['accounts', 'billing', 'metrics', 'plans', 'site/quotes', 'site/quotes/settings', 'catalogs/legal-parameters'],
        ['support-tickets', 'support-access', 'catalogs/holidays', 'assistant', 'audit', 'health', 'site/requests', 'site/leads', 'site/home', 'site/complaints', 'site/settings']],
    'Ventas' => ['sales', ['accounts', 'plans', 'site/requests', 'site/quotes', 'site/demos', 'site/leads', 'site/partners'],
        ['billing', 'metrics', 'support-tickets', 'health', 'audit', 'site/home', 'site/pages', 'site/complaints', 'site/chatbot', 'site/settings']],
    'Contenido web' => ['web_content', ['site/home', 'site/pages', 'site/success-stories', 'site/resources', 'site/help', 'site/product-updates', 'site/campaigns', 'site/webinars', 'site/newsletter', 'site/media', 'site/analytics', 'site/settings'],
        ['accounts', 'plans', 'assistant', 'site/requests', 'site/leads', 'site/quotes', 'site/complaints', 'site/chatbot']],
]);

it('Ventas prepara la cotización y Cobranzas confirma el pago; crear la cuenta de una solicitud pide poder cambiar cuentas', function () {
    $any = '00000000-0000-0000-0000-000000000001';
    rolesAs('sales');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->postJson("/api/v1/internal/site/quotes/{$any}/confirm-payment", [], $h)->assertForbidden();
    $this->postJson("/api/v1/internal/site/quotes/{$any}/reject-evidence", [], $h)->assertForbidden();
    $this->postJson("/api/v1/internal/site/requests/{$any}/convert", [], $h)->assertForbidden();
    expect($this->postJson('/api/v1/internal/site/quotes', [], $h)->status())->toBe(422)
        ->and($this->postJson("/api/v1/internal/site/quotes/{$any}/send", [], $h)->status())->toBe(404);
    rolesAs('billing');
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $this->postJson('/api/v1/internal/site/quotes', [], $h)->assertForbidden();
    $this->postJson("/api/v1/internal/site/quotes/{$any}/send", [], $h)->assertForbidden();
    expect($this->postJson("/api/v1/internal/site/quotes/{$any}/reject-evidence", ['reason' => 'No se lee la constancia'], $h)->status())->toBe(404);
    // Quien cambia cuentas también cambia los módulos y la conservación de la empresa.
    expect($this->getJson("/api/v1/internal/companies/{$any}/retention", $h)->status())->not->toBe(403)
        ->and($this->putJson("/api/v1/internal/companies/{$any}/modules/MAG/override", [], $h)->status())->not->toBe(403);
});

it('los avisos llegan a quien los atiende, también a los roles creados a mano', function () {
    $db = DB::connection('platform');
    $db->beginTransaction();
    try {
        $db->insert("insert into platform_roles (code, name, permissions) values ('prueba_avisos', 'Prueba Avisos', '{\"site_content\": \"edit\"}'), ('prueba_mira', 'Prueba Mira', '{\"site_content\": \"view\", \"site_sales\": \"view\"}')");
        $db->insert("insert into demo_requests (request_type, full_name, company_name, email, status, privacy_consent) values ('demo', 'Ana', 'Prueba avisos', 'ana.avisos@example.com', 'new', true)");
        $db->insert("insert into site_testimonials (author_name, quote, status) values ('Prueba', 'Texto de prueba para el aviso', 'pending_approval')");
        $admin = $db->selectOne('select id from users where lower(email) = ?', [ADMIN_EMAIL])->id;
        PlatformAccess::flush();
        $keys = function (string $role) use ($admin) {
            $user = (new User)->forceFill(['id' => $admin, 'is_platform_staff' => true, 'platform_role' => $role]);
            $request = Request::create('/api/v1/internal/notifications');
            $request->setUserResolver(fn () => $user);

            return collect(app()->call([app(PlatformNotificationsController::class), 'index'], ['request' => $request])->getData(true)['data'])->pluck('key')->all();
        };
        expect($keys('owner'))->toContain('requests_new', 'testimonials_pending')
            ->and($keys('sales'))->toContain('requests_new')->not->toContain('testimonials_pending', 'complaints_overdue', 'sat_form_review')
            ->and($keys('web_content'))->toContain('testimonials_pending')->not->toContain('requests_new', 'leads_new')
            ->and($keys('prueba_avisos'))->toContain('testimonials_pending')
            ->and($keys('prueba_mira'))->not->toContain('testimonials_pending', 'requests_new')   // solo mira: no lo atiende
            ->and($keys('billing'))->not->toContain('requests_new', 'testimonials_pending', 'tickets_open')
            ->and($keys('support'))->not->toContain('requests_new', 'testimonials_pending', 'quotes_payment');

        // Correos: el configurado manda; sin él, quien atiende la sección. Soporte prepara: no recibe los de decidir.
        $db->update("update users set platform_role = 'prueba_avisos' where id = ?", [$admin]);
        $email = $db->selectOne('select email from users where id = ?', [$admin])->email;
        expect(PlatformAccess::mailTo(['', null], 'site_content'))->toContain($email)
            ->and(PlatformAccess::mailTo(['', null], 'billing'))->not->toContain($email)
            ->and(PlatformAccess::mailTo([null, 'equipo@example.com'], 'site_content'))->toBe(['equipo@example.com']);
        $db->update("update users set platform_role = 'support' where id = ?", [$admin]);
        expect(PlatformAccess::mailTo([], 'site_content'))->not->toContain($email);
    } finally {
        $db->rollBack();
        PlatformAccess::flush();
    }
});

it('el buscador solo encuentra lo que el rol puede ver', function () {
    DB::connection('platform')->insert("insert into marketing_leads (full_name, email, source) values ('Buscable Prueba', 'buscable.prueba@example.com', 'demo') on conflict do nothing");
    try {
        $h = authHeaders(tokenFor(ADMIN_EMAIL));   // una sola sesión: el rol se lee en cada pedido
        foreach (['sales' => 1, 'web_content' => 0, 'billing' => 0, 'support' => 0] as $role => $n) {   // a Soporte no se lo asignaron
            rolesAs($role);
            $r = $this->getJson('/api/v1/internal/search?q=buscable', $h)->assertOk()->json('data');
            expect(count($r['leads']))->toBe($n);
        }
        rolesAs('web_content');
        expect($this->getJson('/api/v1/internal/search?q=and', $h)->json('data'))->toBe(['companies' => [], 'tickets' => [], 'leads' => []]);
    } finally {
        DB::connection('platform')->update("update marketing_leads set deleted_at = now() where email = 'buscable.prueba@example.com' and deleted_at is null");
    }
});

it('el Dueño ve todo y Soporte, solo lo que atiende', function () {
    $me = $this->getJson('/api/v1/me', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk();
    expect($me->json('platform_permissions.team'))->toBe('edit')->and($me->json('platform_permissions.providers'))->toBe('edit')->and($me->json('platform_permissions.site_settings'))->toBe('edit');

    rolesAs('support');
    $me = $this->getJson('/api/v1/me', authHeaders(tokenFor(ADMIN_EMAIL)))->assertOk()->json('platform_permissions');
    expect(array_keys($me))->toEqualCanonicalizing(['accounts', 'tickets', 'support_access', 'site_sales', 'site_content', 'site_care', 'health'])->and($me['accounts'])->toBe('view');
});

it('todas las rutas del panel son de una sección o están reservadas a propósito', function () {
    $free = ['notifications', 'home', 'search', 'team', 'platform-roles', 'setup'];
    $orphans = collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/internal/'))
        ->filter(fn ($r) => PlatformAccess::sectionsOf($r->uri(), $r->methods()[0]) === [] && ! in_array(explode('/', $r->uri())[3], $free, true))
        ->map(fn ($r) => $r->uri())->values()->all();
    expect($orphans)->toBe([]);
});
