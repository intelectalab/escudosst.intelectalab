<?php

// Observaciones del análisis externo (commit 370f727) sobre WEB, SUS y el proveedor de la app: permisos de Soporte sobre
// lo publicado, máquina de estados de webinars, carreras en publicar y cobrar, archivos privados del sitio, enlaces de la
// barra de anuncio, PATCH vacíos y el límite de la verificación pública.
//
// La conexión 'platform' no entra en la transacción de la prueba: todo lo suyo va en una transacción que se revierte al
// final (como SiteGrowthTest).

use App\Core\Support\LegalParams;
use App\Modules\SUS\Services\RenewalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function analisisApi(string $method, string $uri, array $data = [])
{
    return test()->json($method, '/api/v1/internal/'.$uri, $data, authHeaders(tokenFor(ADMIN_EMAIL)));
}

/** El Dueño de la base de pruebas pasa a Soporte (se revierte con la transacción de la prueba). */
function analisisComoSoporte(): void
{
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$admin]);
    app('auth')->forgetGuards();
}

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Mail::fake();
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

it('novedades: publicar dos veces programa un solo boletín y Soporte no cambia una publicada', function () {
    $id = analisisApi('POST', 'site/product-updates', ['title' => 'Novedad análisis prueba', 'body' => 'Ahora puedes descargar el reporte mensual en PDF desde el tablero.',
        'category' => 'new', 'notify_subscribers' => true])->assertCreated()->json('data.id');
    analisisApi('POST', "site/product-updates/{$id}/publish")->assertNoContent();
    analisisApi('POST', "site/product-updates/{$id}/publish")->assertNoContent();
    expect((int) DB::connection('platform')->selectOne("select count(*) as n from newsletter_issues where subject = 'Novedad: Novedad análisis prueba'")->n)->toBe(1);

    $draft = analisisApi('POST', 'site/product-updates', ['title' => 'Borrador análisis prueba', 'body' => 'Texto del borrador que Soporte todavía puede corregir.',
        'category' => 'new'])->assertCreated()->json('data.id');

    analisisComoSoporte();
    $edit = ['title' => 'Cambio de Soporte', 'body' => 'Soporte intenta cambiar el texto de lo que ya salió al público.', 'category' => 'new'];
    analisisApi('PUT', "site/product-updates/{$id}", $edit)->assertForbidden();
    analisisApi('POST', "site/product-updates/{$id}/archive")->assertForbidden();
    analisisApi('PUT', "site/product-updates/{$draft}", $edit)->assertNoContent();
    expect(DB::connection('platform')->selectOne('select title from product_updates where id = ?', [$id])->title)->toBe('Novedad análisis prueba');
});

it('webinars: solo las transiciones de docs/06 §46 y Soporte no cambia uno publicado', function () {
    $id = analisisApi('POST', 'site/webinars', ['title' => 'Webinar análisis prueba', 'speaker_name' => 'Ana Ponente', 'starts_at' => now()->addDays(3)->toIso8601String(),
        'duration_minutes' => 60, 'meeting_provider' => 'meet', 'meeting_url' => 'https://meet.google.com/abc-defg-hij', 'capacity' => 10])->assertCreated()->json('data.id');
    analisisApi('POST', "site/webinars/{$id}/finish")->assertStatus(409);   // un borrador no se termina
    analisisApi('POST', "site/webinars/{$id}/live")->assertStatus(409);
    analisisApi('POST', "site/webinars/{$id}/publish")->assertNoContent();
    analisisApi('POST', "site/webinars/{$id}/publish")->assertStatus(409);  // ya publicado
    analisisApi('POST', "site/webinars/{$id}/cancel")->assertNoContent();
    analisisApi('POST', "site/webinars/{$id}/live")->assertStatus(409);     // cancelado no pasa a en vivo
    expect(DB::connection('platform')->selectOne('select status from webinars where id = ?', [$id])->status)->toBe('cancelled');

    $pub = analisisApi('POST', 'site/webinars', ['title' => 'Webinar análisis dos', 'speaker_name' => 'Ana Ponente', 'starts_at' => now()->addDays(4)->toIso8601String(),
        'duration_minutes' => 60, 'meeting_provider' => 'meet', 'meeting_url' => 'https://meet.google.com/abc-defg-hij', 'capacity' => 10])->assertCreated()->json('data.id');
    analisisApi('POST', "site/webinars/{$pub}/publish")->assertNoContent();
    analisisComoSoporte();
    analisisApi('PUT', "site/webinars/{$pub}", ['title' => 'Cambio de Soporte', 'speaker_name' => 'Otro Ponente', 'starts_at' => now()->addDays(5)->toIso8601String(),
        'duration_minutes' => 60, 'meeting_provider' => 'meet', 'meeting_url' => 'https://meet.google.com/abc-defg-hij', 'capacity' => 10])->assertForbidden();
});

it('la barra de anuncio solo acepta rutas del sitio o https y se guardan solo las claves conocidas', function () {
    $base = DB::connection('platform')->selectOne('select trade_name, legal_name, ruc from site_settings where singleton');
    $settings = fn (array $bar, array $social = []) => ['trade_name' => $base->trade_name ?: 'EscudoSST', 'legal_name' => $base->legal_name ?: 'Empresa S.A.C.',
        'ruc' => preg_match('/^(10|15|17|20)\d{9}$/', (string) $base->ruc) ? $base->ruc : '20123456789', 'announcement_bar' => $bar, 'social_links' => $social];

    foreach (['javascript:alert(1)', '//otro-sitio.test', 'http://sin-https.test', 'data:text/html,hola'] as $bad) {
        analisisApi('PATCH', 'site/settings', $settings(['text' => 'Aviso', 'link' => $bad, 'active' => true]))->assertStatus(422)->assertJsonValidationErrors('announcement_bar.link');
    }
    analisisApi('PATCH', 'site/settings', $settings(['text' => 'Aviso', 'link' => '/planes', 'active' => true, 'otra' => 'x'], ['linkedin' => 'https://www.linkedin.com/company/x', 'raro' => 'https://x.test']))
        ->assertNoContent();
    $row = DB::connection('platform')->selectOne('select announcement_bar, social_links from site_settings where singleton');
    expect(array_keys(json_decode($row->announcement_bar, true)))->not->toContain('otra')
        ->and(array_keys(json_decode($row->social_links, true)))->toBe(['linkedin']);
});

it('un PATCH vacío de los catálogos globales responde 422, no 500', function () {
    $std = DB::connection('platform')->selectOne('select id from iso_standards where deleted_at is null limit 1');
    $kpi = DB::connection('platform')->selectOne('select id from kpi_definitions where company_id is null and deleted_at is null limit 1');
    if ($std) {
        analisisApi('PATCH', "catalogs/iso-standards/{$std->id}", [])->assertStatus(422);
    }
    if ($kpi) {
        analisisApi('PATCH', "catalogs/kpis/{$kpi->id}", [])->assertStatus(422);
    }
    expect($std ?? $kpi)->not->toBeNull();
});

it('los archivos privados del sitio no salen por la dirección pública de recursos', function () {
    $db = DB::connection('platform');
    foreach (['payment_evidence', 'quote_pdf', 'story_consent', 'report'] as $kind) {
        $id = $db->selectOne("insert into site_assets (kind, disk, path, mime_type, size_bytes) values (?, 'local', ?, 'application/pdf', 10) returning id",
            [$kind, 'private/analisis-'.$kind.'.pdf'])->id;
        $this->get("/api/v1/public/site/assets/{$id}")->assertNotFound();
    }
});

it('un doble envío del mismo pago no lo registra dos veces', function () {
    $sub = DB::connection('platform')->selectOne("select s.id from subscriptions s join plans p on p.id = s.plan_id
        where s.company_id = ? and s.deleted_at is null and s.status in ('active', 'trialing', 'past_due', 'read_only') and p.code <> 'K' order by s.started_at desc limit 1", [AGRO_ID]);
    expect($sub)->not->toBeNull();
    $pay = ['amount' => 123.45, 'method' => 'transfer', 'paid_at' => now()->toDateString(), 'reference' => 'OP-ANALISIS-1', 'periods' => 1];
    analisisApi('POST', "subscriptions/{$sub->id}/payments", $pay)->assertCreated();
    analisisApi('POST', "subscriptions/{$sub->id}/payments", $pay)->assertStatus(409);
    expect((int) DB::connection('platform')->selectOne("select count(*) as n from payments p join invoices i on i.id = p.invoice_id
        where i.subscription_id = ? and p.reference = 'OP-ANALISIS-1'", [$sub->id])->n)->toBe(1);
});

it('el proceso diario no devuelve a «pago pendiente» una suscripción que se pagó mientras corría', function () {
    $db = DB::connection('platform');
    $sub = $db->selectOne('select s.id from subscriptions s where s.company_id = ? and s.deleted_at is null order by s.started_at desc limit 1', [AGRO_ID]);
    $db->update("update subscriptions set status = 'active', current_period_end = now() - interval '1 day', grace_until = null where id = ?", [$sub->id]);
    $renewal = app(RenewalService::class);
    $stale = $renewal->row($sub->id);   // lo que leyó el proceso diario
    // Entre la lectura y el cambio, el Dueño registra el pago: el periodo se extiende.
    $db->update("update subscriptions set current_period_end = now() + interval '1 month' where id = ?", [$sub->id]);

    $transition = new ReflectionMethod(RenewalService::class, 'transition');
    $done = $transition->invoke($renewal, $stale, 'past_due', 'subscription_past_due', ['grace_until' => now()->addDays(5)->toIso8601String()], 'past_due',
        ['end' => (string) $stale->current_period_end]);
    expect($done)->toBeFalse()
        ->and($db->selectOne('select status from subscriptions where id = ?', [$sub->id])->status)->toBe('active');
});

it('cambiar ?empresa= en cada consulta no salta el límite por IP de la verificación pública', function () {
    $limit = max(1, (int) LegalParams::number('certificate_verify_rate_limit', 30));
    $last = null;
    for ($i = 0; $i <= $limit; $i++) {
        $last = $this->getJson('/api/v1/public/verify/certificate/NOEXISTE-'.$i.'?empresa='.Str::uuid());
    }
    $last->assertStatus(429);
});
