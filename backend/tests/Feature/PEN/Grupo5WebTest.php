<?php

// Pendientes de código, grupo 5 (M-WEB): páginas en revisión, programadas y con historial; políticas con vigencia futura;
// solicitudes «demo realizada» y spam; intentos rechazados en auditoría; respuesta del reclamo con adjunto; búsquedas sin
// resultado y «más vistos» del centro de ayuda; logo del sitio en los correos.

use App\Modules\Consultora\MailBrand;
use App\Modules\WEB\Http\Controllers\PartnersController;
use App\Modules\WEB\Http\Controllers\SitePagesController;
use App\Modules\WEB\Mail\NewsletterIssueMail;
use App\Modules\WEB\Mail\SiteRequestMail;
use App\Modules\WEB\Services\LegalDocumentsService;
use App\Modules\WEB\Services\ReferralLifecycle;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->beginTransaction();
    $this->h = authHeaders(tokenFor(ADMIN_EMAIL));
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function g5Complaint(): string
{
    Mail::fake();
    $code = test()->postJson('/api/v1/public/complaints', [
        'consumer_full_name' => 'Ana Reclamo Pérez', 'consumer_document_type' => 'DNI', 'consumer_document_number' => '45678912', 'consumer_email' => 'ana.reclamo@prueba.test',
        'consumer_address' => 'Av. Lima 123', 'item_type' => 'service', 'item_description' => 'Plan Esencial', 'complaint_type' => 'claim',
        'detail' => 'No pude ingresar al sistema durante dos días.', 'consumer_request' => 'Que me descuenten esos días.', 'privacy_consent' => true,
    ])->assertCreated()->json('data.complaint_code');

    return DB::connection('platform')->selectOne('select id from consumer_complaints where complaint_code = ?', [$code])->id;
}

function g5Page(): array
{
    $db = DB::connection('platform');
    $id = $db->selectOne("insert into site_pages (slug, page_type, title, summary, blocks, status) values (?, 'landing', 'Página G5', 'Resumen G5',
        '[{\"type\":\"text\",\"title\":\"Hola\",\"body\":\"Texto de la página.\"}]'::jsonb, 'draft') returning id", ['g5-'.random_int(10000, 99999)])->id;

    return [$id, $db];
}

it('la página va a revisión, se programa y se publica sola, y guarda su historial de versiones', function () {
    [$id, $db] = g5Page();
    $this->postJson("/api/v1/internal/site/pages/{$id}/review", [], $this->h)->assertNoContent();
    expect($db->selectOne('select status, review_requested_at from site_pages where id = ?', [$id]))->status->toBe('in_review')->review_requested_at->not->toBeNull();

    $this->postJson("/api/v1/internal/site/pages/{$id}/schedule", ['at' => now('America/Lima')->subHour()->format('Y-m-d H:i')], $this->h)->assertStatus(422);
    $this->postJson("/api/v1/internal/site/pages/{$id}/schedule", ['at' => now('America/Lima')->addDay()->format('Y-m-d H:i')], $this->h)->assertNoContent();
    expect($db->selectOne('select status from site_pages where id = ?', [$id])->status)->toBe('scheduled');

    // Llega la hora: la tarea de cada minuto la publica y queda la versión 1.
    $db->update("update site_pages set scheduled_at = now() - interval '1 minute' where id = ?", [$id]);
    expect(SitePagesController::runScheduled())->toBeGreaterThanOrEqual(1);
    $p = $db->selectOne('select status, scheduled_at from site_pages where id = ?', [$id]);
    expect($p->status)->toBe('published')->and($p->scheduled_at)->toBeNull();
    $versions = $this->getJson("/api/v1/internal/site/pages/{$id}/versions", $this->h)->assertOk()->json('data');
    expect($versions)->toHaveCount(1)->and($versions[0]['title'])->toBe('Página G5');

    // Se cambia el título y se publica otra vez (versión 2); restaurar la 1 devuelve el título al borrador.
    $db->update("update site_pages set title = 'Página G5 cambiada' where id = ?", [$id]);
    $this->postJson("/api/v1/internal/site/pages/{$id}/publish", [], $this->h)->assertNoContent();
    expect($this->getJson("/api/v1/internal/site/pages/{$id}/versions", $this->h)->json('data'))->toHaveCount(2);
    $this->postJson("/api/v1/internal/site/pages/{$id}/versions/1/restore", [], $this->h)->assertOk();
    expect($db->selectOne('select title from site_pages where id = ?', [$id])->title)->toBe('Página G5');
    $this->postJson("/api/v1/internal/site/pages/{$id}/versions/9/restore", [], $this->h)->assertNotFound();
});

it('la página guarda la URL canónica y rechaza una que no es https ni ruta del sitio', function () {
    [$id, $db] = g5Page();
    $p = $this->getJson("/api/v1/internal/site/pages/{$id}", $this->h)->assertOk()->json('data');
    $base = ['slug' => $p['slug'], 'title' => $p['title'], 'summary' => $p['summary'], 'blocks' => $p['blocks'], 'version' => $p['version']];
    $this->patchJson("/api/v1/internal/site/pages/{$id}", $base + ['canonical_url' => 'http://otro.test/x'], $this->h)->assertStatus(422);
    $this->patchJson("/api/v1/internal/site/pages/{$id}", $base + ['canonical_url' => '/sectores/mineria'], $this->h)->assertOk();
    expect($db->selectOne('select canonical_url from site_pages where id = ?', [$id])->canonical_url)->toBe('/sectores/mineria');
});

it('una política con vigencia futura queda programada y entra en vigencia sola', function () {
    $db = DB::connection('platform');
    $terms = collect($this->getJson('/api/v1/internal/site/legal', $this->h)->json('data'))->firstWhere('doc_type', 'terms');
    $draft = $terms['versions'][0]['id'];
    $this->patchJson("/api/v1/internal/site/legal/versions/{$draft}", ['content' => "## 1. Objeto\n\nTexto final G5.", 'summary_of_changes' => 'G5'], $this->h)->assertNoContent();
    $this->postJson("/api/v1/internal/site/legal/versions/{$draft}/publish", ['legal_reviewed_by' => 'Dra. G5', 'effective_from' => now()->addDays(10)->toDateString()], $this->h)->assertNoContent();
    expect($db->selectOne('select status from legal_document_versions where id = ?', [$draft])->status)->toBe('scheduled');

    $db->update("update legal_document_versions set effective_from = now() - interval '1 minute' where id = ?", [$draft]);
    expect(app(LegalDocumentsService::class)->activateScheduled())->toBeGreaterThanOrEqual(1);
    expect($db->selectOne('select status from legal_document_versions where id = ?', [$draft])->status)->toBe('published')
        ->and($db->selectOne('select current_version_id from legal_documents where id = ?', [$terms['id']])->current_version_id)->toBe($draft);
});

it('una solicitud nueva puede marcarse como spam y queda cerrada; la demo realizada es un estado', function () {
    $db = DB::connection('platform');
    $id = $db->selectOne("insert into demo_requests (request_type, full_name, company_name, email, privacy_consent) values ('demo', 'Spam G5', 'X', 'spam.g5@prueba.test', true) returning id")->id;
    $this->patchJson("/api/v1/internal/site/requests/{$id}", ['status' => 'spam'], $this->h)->assertSuccessful();
    expect($db->selectOne('select status from demo_requests where id = ?', [$id])->status)->toBe('spam');
    $this->patchJson("/api/v1/internal/site/requests/{$id}", ['status' => 'contacted'], $this->h)->assertStatus(409);

    $other = $db->selectOne("insert into demo_requests (request_type, full_name, company_name, email, privacy_consent, status) values ('demo', 'Demo G5', 'Y', 'demo.g5@prueba.test', true, 'contacted') returning id")->id;
    $this->patchJson("/api/v1/internal/site/requests/{$other}", ['status' => 'spam'], $this->h)->assertStatus(409);
    $this->patchJson("/api/v1/internal/site/requests/{$other}", ['status' => 'demo_done'], $this->h)->assertSuccessful();
});

it('soporte no exporta leads ni métricas ni envía el boletín, y el intento queda en auditoría', function () {
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    DB::connection('pgsql')->select("select set_config('app.user_id', ?, false)", [$admin]);
    DB::connection('pgsql')->update("update users set platform_role = 'support' where id = ?", [$admin]);
    app('auth')->forgetGuards();
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $since = DB::connection('platform')->selectOne('select now() as t')->t;

    $this->getJson('/api/v1/internal/site/leads/export', $h)->assertForbidden();
    $this->getJson('/api/v1/internal/site/analytics/export', $h)->assertForbidden();
    $this->postJson('/api/v1/internal/site/newsletter/issues/00000000-0000-0000-0000-000000000001/send', [], $h)->assertForbidden();

    $paths = collect(DB::connection('platform')->select("select changes->>'path' as path from audit_logs where action = 'platform_action_denied' and actor_user_id = ? and created_at >= ?", [$admin, $since]))->pluck('path');
    expect($paths)->toContain('/api/v1/internal/site/leads/export', '/api/v1/internal/site/analytics/export')
        ->and($paths->filter(fn ($p) => str_contains($p, '/send'))->count())->toBe(1);
});

it('la hoja de reclamación y sus eventos no se eliminan y el intento queda registrado', function () {
    $c = (object) ['id' => g5Complaint()];
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL])->id;
    $this->deleteJson("/api/v1/internal/site/complaints/{$c->id}", [], $this->h)->assertStatus(409);
    $this->deleteJson("/api/v1/internal/site/complaints/{$c->id}/events/00000000-0000-0000-0000-000000000001", [], $this->h)->assertStatus(409);
    $acts = collect(DB::connection('platform')->select("select action from audit_logs where actor_user_id = ? and action like 'complaint_%delete_denied' and created_at >= now() - interval '1 minute'", [$admin]))->pluck('action');
    expect($acts)->toContain('complaint_delete_denied', 'complaint_event_delete_denied');
});

it('la respuesta del reclamo puede llevar un archivo adjunto que no cambia después', function () {
    $id = g5Complaint();
    $pdf = UploadedFile::fake()->createWithContent('respuesta.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $this->post("/api/v1/internal/site/complaints/{$id}/actions", ['action' => 'note', 'text' => 'Nota', 'file' => $pdf], $this->h)->assertStatus(422);
    $this->post("/api/v1/internal/site/complaints/{$id}/actions", ['action' => 'answer', 'text' => 'Te devolvemos los dos días.', 'channel' => 'email', 'file' => $pdf], $this->h)->assertNoContent();
    expect(DB::connection('platform')->selectOne('select answer_file_id from consumer_complaints where id = ?', [$id])->answer_file_id)->not->toBeNull();
    $this->get("/api/v1/internal/site/complaints/{$id}/answer-file", $this->h)->assertOk();
    // La base no deja cambiar el adjunto ya emitido.
    expect(fn () => DB::connection('platform')->update('update consumer_complaints set answer_file_id = null where id = ?', [$id]))->toThrow(QueryException::class);
});

it('el centro de ayuda registra las búsquedas sin resultado y muestra los más vistos', function () {
    $db = DB::connection('platform');
    $q = 'zzz g5 sin resultado '.random_int(1000, 9999);
    $this->getJson('/api/v1/public/help/articles?q='.urlencode($q))->assertOk()->assertJsonPath('data', []);
    $this->getJson('/api/v1/public/help/articles?q='.urlencode(strtoupper($q)))->assertOk();
    $m = $db->selectOne('select id, misses from help_search_misses where query = ?', [$q]);
    expect($m->misses)->toBe(2);

    $panel = $this->getJson('/api/v1/internal/site/help', $this->h)->assertOk()->json('data');
    expect(collect($panel['search_misses'])->pluck('query'))->toContain($q)->and($panel['articles'][0] ?? [])->toHaveKey('views_90d');
    $this->postJson("/api/v1/internal/site/help/search-misses/{$m->id}/resolve", [], $this->h)->assertNoContent();
    expect(collect($this->getJson('/api/v1/internal/site/help', $this->h)->json('data.search_misses'))->pluck('query'))->not->toContain($q);

    $art = $db->selectOne("select a.slug from help_articles a join help_categories c on c.id = a.category_id where a.status = 'published' and a.deleted_at is null and c.status = 'active' limit 1");
    if ($art) {
        $db->insert("insert into site_events (occurred_at, event_type, path, source, device, session_hash) select now(), 'page_view', ?, 'direct', 'desktop', repeat('a', 64) from generate_series(1, 500)", ['/ayuda/'.$art->slug]);
        expect(collect($this->getJson('/api/v1/public/help/popular')->assertOk()->json('data'))->pluck('slug')->first())->toBe($art->slug);
    }
});

it('los correos llevan el logo del sitio en la cabecera cuando el dueño lo subió', function () {
    $db = DB::connection('platform');
    $asset = $db->selectOne("insert into site_assets (kind, disk, path, mime_type, size_bytes) values ('logo', 'local', 'site/logo-g5.png', 'image/png', 10) returning id")->id;
    $db->update('update site_settings set logo_file_id = ?, logo_dark_file_id = null where singleton', [$asset]);
    MailBrand::forgetSiteLogo();
    MailBrand::use(null);
    $html = (new SiteRequestMail('Ana', 'Título', 'Texto'))->render();
    expect($html)->toContain("/api/v1/public/site/assets/{$asset}");
    MailBrand::forgetSiteLogo();
});

it('el dueño anonimiza un interesado ante una solicitud ARCO, con motivo y sin deshacer', function () {
    $db = DB::connection('platform');
    $mail = 'arco.g5.'.random_int(1000, 9999).'@prueba.test';
    $lead = $db->selectOne("insert into marketing_leads (email, full_name, company_name, phone, source, privacy_consent) values (?, 'Luis Arco', 'Empresa Arco', '987654321', 'contact', true) returning id", [$mail])->id;
    $req = $db->selectOne("insert into demo_requests (request_type, full_name, company_name, email, phone, privacy_consent) values ('demo', 'Luis Arco', 'Empresa Arco', ?, '987654321', true) returning id", [$mail])->id;

    $this->postJson("/api/v1/internal/site/leads/{$lead}/anonymize", [], $this->h)->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/internal/site/leads/{$lead}/anonymize", ['reason' => 'Correo del 10/12/2026 pidiendo cancelación'], $this->h)->assertOk()->assertJsonPath('data.leads', 1);

    $l = $db->selectOne('select email, full_name, phone, deleted_at from marketing_leads where id = ?', [$lead]);
    expect($l->full_name)->toBeNull()->and($l->phone)->toBeNull()->and($l->email)->toEndWith('@anonimo.invalid')->and($l->deleted_at)->not->toBeNull();
    $r = $db->selectOne('select full_name, email, phone from demo_requests where id = ?', [$req]);
    expect($r->full_name)->toBe('Anonimizado')->and($r->email)->toEndWith('@anonimo.invalid')->and($r->phone)->toBeNull();
    expect($db->selectOne("select reason from audit_logs where action = 'lead_arco_anonymized' and entity_id = ?", [$lead])->reason)->toContain('cancelación');
    $this->postJson("/api/v1/internal/site/leads/{$lead}/anonymize", ['reason' => 'Otra vez la misma solicitud'], $this->h)->assertNotFound();
});

it('el referido pasa a cliente al pagar la suscripción y a cancelado cuando la cuenta la termina (eventos de SUS)', function () {
    $db = DB::connection('platform');
    $this->postJson('/api/v1/public/partners', ['partner_type' => 'consultancy', 'full_name' => 'Ref G5', 'email' => 'ref.g5@consultora.test', 'company_name' => 'Ref G5 SAC',
        'ruc' => '20100047218', 'privacy_consent' => true])->assertCreated();
    $app = collect($this->getJson('/api/v1/internal/site/partners', $this->h)->json('data.applications'))->firstWhere('email', 'ref.g5@consultora.test');
    $this->postJson("/api/v1/internal/site/partners/{$app['id']}/review", ['approve' => true, 'code' => 'ref-g5'], $this->h)->assertOk();
    $acc = $db->selectOne("select c.account_id, c.ruc from companies c join subscriptions s on s.company_id = c.id and s.deleted_at is null
                            where c.deleted_at is null and c.ruc <> '20100047218' group by c.account_id, c.ruc having bool_or(s.status = 'active') limit 1");
    PartnersController::attribute('REF-G5', $acc->account_id, trim($acc->ruc), null);
    $ref = $db->selectOne('select id, status from referrals where account_id = ? and deleted_at is null order by created_at desc limit 1', [$acc->account_id]);
    expect($ref->status)->toBe('trial');

    expect(ReferralLifecycle::syncAccount($acc->account_id))->toBe(1);
    $r = $db->selectOne('select status, converted_at from referrals where id = ?', [$ref->id]);
    expect($r->status)->toBe('customer')->and($r->converted_at)->not->toBeNull();

    $db->update("update subscriptions set status = 'cancelled' where company_id in (select id from companies where account_id = ?) and deleted_at is null", [$acc->account_id]);
    ReferralLifecycle::syncAll();
    expect($db->selectOne('select status from referrals where id = ?', [$ref->id])->status)->toBe('cancelled');
});

it('el boletín cuenta la primera apertura y el primer clic de cada suscriptor', function () {
    Mail::fake();
    $this->postJson('/api/v1/public/newsletter', ['email' => 'nl.g5@boletin.test', 'topics' => ['regulations'], 'privacy_consent' => true])->assertCreated();
    $url = null;
    Mail::assertSent(SiteRequestMail::class, function ($m) use (&$url) {
        $url = $m->buttonUrl;

        return true;
    });
    $this->postJson('/api/v1/public/newsletter/confirm', ['token' => basename((string) $url)])->assertJsonPath('data.result', 'confirmed');
    $id = $this->postJson('/api/v1/internal/site/newsletter/issues', [
        'subject' => 'Boletín G5 con enlace', 'topics' => ['regulations'], 'body' => '<p>Revisa <a href="https://example.test/guia?x=1">la guía nueva</a> del mes.</p>',
    ], $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/internal/site/newsletter/issues/{$id}/send", [], $this->h)->assertOk();

    $mail = null;
    Mail::assertSent(NewsletterIssueMail::class, function ($m) use (&$mail) {
        if ($m->hasTo('nl.g5@boletin.test')) {
            $mail = $m;
        }

        return true;
    });
    expect($mail->trackingPixel)->toContain('/public/newsletter/o/');
    preg_match('/href="([^"]+\/public\/newsletter\/c\/[^"]+)"/', $mail->blocks[0]['html'], $m);
    $click = html_entity_decode($m[1]);
    $path = fn (string $u) => substr($u, strpos($u, '/api/v1/'));

    $this->get($path($mail->trackingPixel))->assertOk()->assertHeader('Content-Type', 'image/gif');
    $this->get($path($mail->trackingPixel))->assertOk();
    $this->get($path($click))->assertRedirect('https://example.test/guia?x=1');
    $this->get(str_replace('guia', 'otra', $path($click)))->assertNotFound();   // la firma cubre el enlace: no hay redirección abierta
    $i = DB::connection('platform')->selectOne('select opens_count, clicks_count from newsletter_issues where id = ?', [$id]);
    expect($i->opens_count)->toBe(1)->and($i->clicks_count)->toBe(1);
});
