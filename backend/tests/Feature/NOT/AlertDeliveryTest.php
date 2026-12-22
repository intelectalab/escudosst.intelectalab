<?php

// Entrega de avisos por correo y WhatsApp (M-NOT, docs/09 §2–3): un aviso crítico sale por correo al momento y por
// WhatsApp a quien lo aceptó; sin aceptación o con el canal apagado queda «suppressed»; sin WhatsApp en vivo no se intenta;
// el resumen diario va en un solo WhatsApp por persona; el reportante recibe la respuesta al cerrarse su reporte.
// Todo queda en notification_deliveries. Nada sale a internet (Http::fake, Mail::fake).

use App\Core\Support\LegalParams;
use App\Modules\NOT\AlertDelivery;
use App\Modules\NOT\AlertMail;
use App\Modules\REC\RecordsService;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    Mail::fake();
    $this->waRow = DB::connection('platform')->selectOne("select * from platform_providers where code = 'whatsapp'");
    $this->uid = DB::connection('platform')->selectOne('select id from users where email = ?', [PROFESIONAL_EMAIL])->id;
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    $p = $this->waRow;
    DB::connection('platform')->update('update platform_providers set provider = ?, mode = ?, settings = ?::jsonb, secret_enc = ? where code = ?', [$p->provider, $p->mode, $p->settings, $p->secret_enc, 'whatsapp']);
});

function deliveryWaLive(array $settings = []): void
{
    DB::connection('platform')->update("update platform_providers set provider = 'meta', mode = 'live', settings = ?::jsonb, secret_enc = ? where code = 'whatsapp'",
        [json_encode(['phone_id' => '111222333', 'template_alert' => 'alerta_sst', 'template_lang' => 'es'] + $settings), Crypt::encryptString(json_encode(['token' => 'EAA-token-entrega']))]);
}

/** Vincula a la persona con un trabajador de la empresa con (o sin) aceptación de WhatsApp. */
function deliveryWorker(string $uid, bool $optIn): void
{
    app(AccountsService::class)->withCompany(ANDINAS_ID, function ($db) use ($uid, $optIn) {
        $db->update('update workers set user_id = null where company_id = ? and user_id = ?', [ANDINAS_ID, $uid]);
        $doc = (string) random_int(40000000, 79999999);
        $db->insert("insert into workers (company_id, document_type, document_number, document_number_hash, first_name, paternal_last_name, user_id, whatsapp_opt_in, phone_e164)
                     values (?, 'DNI', ?, decode(?, 'hex'), 'Prueba', 'WhatsApp', ?, ?, ?)",
            [ANDINAS_ID, Crypt::encryptString($doc), hash('sha256', $doc.Str::random(6)), $uid, $optIn ? 'true' : 'false', Crypt::encryptString('+51 987 111 222')]);
    });
}

function deliveryNotify(string $uid, string $event, string $priority, string $title = 'Accidente mortal registrado: EV-1'): string
{
    return app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->selectOne(
        "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
         values (?, ?, 'sst_events', ?, ?, ?, 'Accidente mortal EV-1 el 10/11/2026 en Planta.', '/m/acc?t=sst_events&open=x', ?, ?) returning id",
        [ANDINAS_ID, $event, (string) Str::uuid(), $uid, $title, $priority, $event.':'.Str::random(8).':'.$uid])->id);
}

function deliveryRun(): array
{
    return app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => app(AlertDelivery::class)->forCompany($db, ANDINAS_ID));
}

function deliveryRows(string $notification): array
{
    return app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->select('select channel, status, provider_message_id, error_code from notification_deliveries where notification_id = ? order by channel', [$notification]));
}

it('un aviso crítico sale por correo y por WhatsApp a quien lo aceptó, una sola vez', function () {
    deliveryWaLive();
    deliveryWorker($this->uid, true);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.CRIT1']]], 200)]);
    $n = deliveryNotify($this->uid, 'acc.event_registered', 'critical');

    expect(deliveryRun())->toBe(['email' => 1, 'whatsapp' => 1]);
    Mail::assertSent(AlertMail::class, fn ($m) => $m->hasTo(PROFESIONAL_EMAIL) && $m->title === 'Accidente mortal registrado: EV-1');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111222333/messages') && $r['to'] === '51987111222' && $r['template']['name'] === 'alerta_sst'
        && $r['template']['components'][0]['parameters'][0]['text'] === 'Accidente mortal registrado: EV-1');
    $rows = deliveryRows($n);
    expect(array_map(fn ($r) => [$r->channel, $r->status, $r->provider_message_id], $rows))->toBe([['email', 'sent', null], ['whatsapp', 'sent', 'wamid.CRIT1']]);

    expect(deliveryRun())->toBe(['email' => 0, 'whatsapp' => 0]);   // no se repite
    Mail::assertSentCount(1);
});

it('sin aceptación de WhatsApp queda omitido; el correo apagado por la persona no frena un aviso crítico (RN-NOT-05)', function () {
    deliveryWaLive();
    deliveryWorker($this->uid, false);
    Http::fake();
    app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->insert(
        "insert into user_notification_prefs (company_id, user_id, channel, event_category, enabled) values (?, ?, 'email', 'acc', false)", [ANDINAS_ID, $this->uid]));
    $n = deliveryNotify($this->uid, 'acc.event_registered', 'critical');

    // Decisión del grupo B: el crítico pasa por encima de la preferencia personal (el caso no crítico está en DecisionesGrupoBTest).
    expect(deliveryRun())->toBe(['email' => 1, 'whatsapp' => 0]);
    Mail::assertSentCount(1);
    Http::assertNothingSent();
    expect(array_map(fn ($r) => [$r->channel, $r->status, $r->error_code], deliveryRows($n)))->toBe([['email', 'sent', null], ['whatsapp', 'suppressed', 'no_opt_in']]);
});

it('sin WhatsApp en vivo solo hay correo y la campana; el resumen diario va en un solo WhatsApp', function () {
    deliveryWorker($this->uid, true);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.DIG1']]], 200)]);
    DB::connection('platform')->update("update platform_providers set mode = 'test' where code = 'whatsapp'");
    // EPP y capacitación por vencer: la ficha pide app y WhatsApp (no correo inmediato).
    $a = deliveryNotify($this->uid, 'epp.expiring', 'normal', 'EPP por reponer');
    $b = deliveryNotify($this->uid, 'cap.expiring', 'normal', 'Capacitación por vencer');
    expect(deliveryRun()['whatsapp'])->toBe(0);
    Http::assertNothingSent();
    expect(deliveryRows($a))->toBe([]);

    deliveryWaLive(['template_digest' => 'resumen_sst']);
    expect(deliveryRun()['whatsapp'])->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['template']['name'] === 'resumen_sst' && $r['template']['components'][0]['parameters'][1]['text'] === '2');
    expect(deliveryRows($a)[0]->provider_message_id)->toBe('wamid.DIG1')->and(deliveryRows($b)[0]->provider_message_id)->toBe('wamid.DIG1');
});

it('al cerrarse un reporte, el reportante identificado recibe la respuesta por WhatsApp', function () {
    deliveryWaLive(['template_report' => 'reporte_atendido']);
    deliveryWorker($this->uid, true);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.REP1']]], 200)]);
    $rep = app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->selectOne(
        "insert into substandard_reports (company_id, code, report_type, origin, description, reporter_user_id, status, closed_at)
         values (?, 'REP-T-0001', 'unsafe_condition', 'app', 'Cable suelto', ?, 'closed', now()) returning id", [ANDINAS_ID, $this->uid])->id);

    expect(deliveryRun()['whatsapp'])->toBe(1);
    Http::assertSent(fn (Request $r) => $r['template']['name'] === 'reporte_atendido' && $r['template']['components'][0]['parameters'][0]['text'] === 'REP-T-0001');
    $n = app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->selectOne("select id from notifications where event_code = 'act.report_closed' and subject_id = ?", [$rep]));
    expect($n)->not->toBeNull();
    expect(deliveryRun()['whatsapp'])->toBe(0);
});

it('con WhatsApp en vivo, el enlace personal para votar llega por WhatsApp a quien lo aceptó', function () {
    deliveryWaLive(['template_vote' => 'enlace_voto']);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.VOTO1']]], 200)]);
    $h = authHeaders(tokenFor(ESENCIAL_EMAIL), AGRO_ID);
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    DB::update("update elections set deleted_at = now() where deleted_at is null and status not in ('results_published', 'cancelled', 'annulled')");
    $w = [];
    foreach (['Delia', 'Ernesto'] as $i => $name) {
        $w[] = $this->postJson('/api/v1/records/TRB/workers', ['document_number' => (string) (73000010 + $i), 'first_name' => $name, 'paternal_last_name' => 'Voto'], $h)->assertCreated()->json('data.id');
    }
    DB::select("select set_config('app.company_id', ?, false)", [AGRO_ID]);
    DB::update("update workers set hire_on = '2015-01-01', birth_on = '1990-01-01' where id = any(?::uuid[])", ['{'.implode(',', $w).'}']);
    DB::update('update workers set whatsapp_opt_in = true, phone_e164 = ? where id = ?', [Crypt::encryptString('987333444'), $w[1]]);
    $e = $this->postJson('/api/v1/com/elections', ['title' => 'Elección 2026', 'seats_titular' => 1, 'seats_alternate' => 0], $h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/com/elections/{$e}/open-nominations", [], $h)->assertOk();
    $this->postJson("/api/v1/com/elections/{$e}/credentials", [], $h)->assertCreated();

    $sent = app(AccountsService::class)->withCompany(AGRO_ID, fn ($db) => app(AlertDelivery::class)->forCompany($db, AGRO_ID));
    expect($sent['whatsapp'])->toBe(1);
    Http::assertSent(fn (Request $r) => $r['to'] === '51987333444' && $r['template']['name'] === 'enlace_voto'
        && $r['template']['components'][0]['parameters'][0]['text'] === 'Elección 2026'
        && str_contains($r['template']['components'][0]['parameters'][1]['text'], '/votar/'.AGRO_ID.'/'));
});

it('reintenta el correo que falló con espera creciente y marca inválido el correo que rebota', function () {
    $n = deliveryNotify($this->uid, 'acc.event_registered', 'critical');
    app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->insert("insert into notification_deliveries (company_id, notification_id, channel, provider, status, attempt, error_code, attempted_at)
        values (?, ?, 'email', 'smtp', 'failed', 1, 'send_error', now() - interval '10 minutes')", [ANDINAS_ID, $n]));
    deliveryRun();
    $email = collect(deliveryRows($n))->where('channel', 'email')->pluck('status')->all();
    expect($email)->toContain('failed')->toContain('sent');

    // Rebotes: al llegar a max_bounces el correo queda inválido y ya no se le envía.
    DB::connection('platform')->update('update users set email_invalid_at = null where id = ?', [$this->uid]);
    foreach (range(1, (int) LegalParams::number('max_bounces', 3)) as $i) {
        AlertDelivery::bounced(PROFESIONAL_EMAIL, null, 'Buzón inexistente');
    }
    expect(DB::connection('platform')->selectOne('select email_invalid_at from users where id = ?', [$this->uid])->email_invalid_at)->not->toBeNull();
    $m = deliveryNotify($this->uid, 'acc.event_registered', 'critical');
    deliveryRun();
    expect(collect(deliveryRows($m))->firstWhere('channel', 'email')->error_code)->toBe('email_invalid');
    DB::connection('platform')->update('update users set email_invalid_at = null where id = ?', [$this->uid]);

    $h = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $this->get('/api/v1/not/report.xlsx', $h)->assertOk();
});

it('un aviso por tiempo cuyo registro ya se resolvió no se envía: queda «cancelado» (M-NOT §9)', function () {
    // La acción del aviso ya no existe vencida (el id no corresponde a ninguna pendiente): se cancela el envío.
    $n = deliveryNotify($this->uid, 'acr.overdue', 'critical', 'Acción correctiva vencida');
    // Un evento que no es de las alertas por tiempo sale igual.
    $other = deliveryNotify($this->uid, 'acc.event_registered', 'critical');

    expect(deliveryRun()['email'])->toBe(1);
    expect(array_map(fn ($r) => [$r->channel, $r->status, $r->error_code], deliveryRows($n)))->toBe([['email', 'cancelled', 'resolved']]);
    expect(array_map(fn ($r) => [$r->channel, $r->status], deliveryRows($other)))->toBe([['email', 'sent']]);
    Mail::assertSent(AlertMail::class, 1);
});

it('al cerrarse un reporte por QR, quien dejó su celular recibe por WhatsApp el enlace de seguimiento una sola vez', function () {
    deliveryWaLive(['template_report' => 'reporte_atendido']);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.QR1']]], 200)]);
    $rep = app(AccountsService::class)->withCompany(ANDINAS_ID, function ($db) {
        $site = $db->selectOne('select id from sites where company_id = ? and deleted_at is null limit 1', [ANDINAS_ID])->id;
        $point = $db->selectOne("insert into report_points (company_id, code, name, site_id, token_hash) values (?, ?, 'Punto QR', ?, decode(md5(random()::text), 'hex')) returning id",
            [ANDINAS_ID, 'QR-'.random_int(1000, 999999), $site])->id;

        return $db->selectOne("insert into substandard_reports (company_id, code, report_type, origin, report_point_id, description, reporter_contact, status, closed_at)
             values (?, 'REP-QR-0001', 'unsafe_condition', 'qr', ?, 'Escalera rota', ?, 'closed', now()) returning id", [ANDINAS_ID, $point, RecordsService::encryptValue('Luis · 987 654 321')])->id;
    });

    deliveryRun();
    Http::assertSent(fn (Request $r) => $r['to'] === '51987654321' && $r['template']['name'] === 'reporte_atendido'
        && $r['template']['components'][0]['parameters'][0]['text'] === 'REP-QR-0001' && str_contains($r['template']['components'][0]['parameters'][1]['text'], '/seguimiento/'));
    deliveryRun();
    Http::assertSentCount(1);
    expect(app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->selectOne('select feedback_sent_at from substandard_reports where id = ?', [$rep])->feedback_sent_at))->not->toBeNull();
});

it('M-EPP §10: el trabajador sin usuario recibe el resumen diario por WhatsApp (EPP por reponer)', function () {
    deliveryWaLive(['template_digest' => 'resumen_sst']);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.EPPW']]], 200)]);
    $n = app(AccountsService::class)->withCompany(ANDINAS_ID, function ($db) {
        $doc = (string) random_int(40000000, 79999999);
        $w = $db->selectOne("insert into workers (company_id, document_type, document_number, document_number_hash, first_name, paternal_last_name, whatsapp_opt_in, phone_e164)
                             values (?, 'DNI', ?, decode(?, 'hex'), 'Lucho', 'Sinusuario', true, ?) returning id",
            [ANDINAS_ID, Crypt::encryptString($doc), hash('sha256', $doc.Str::random(6)), Crypt::encryptString('+51 987 333 444')])->id;

        return $db->selectOne("insert into notifications (company_id, event_code, subject_type, subject_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                               values (?, 'epp.expiring', 'ppe_deliveries', ?, ?, 'EPP por reponer', 'Tu casco debe reponerse.', '/mi', 'low', ?) returning id",
            [ANDINAS_ID, (string) Str::uuid(), $w, 'epp.expiring:'.Str::random(8)])->id;
    });

    expect(deliveryRun()['whatsapp'])->toBe(1);
    Http::assertSent(fn (Request $r) => $r['to'] === '51987333444' && $r['template']['name'] === 'resumen_sst' && $r['template']['components'][0]['parameters'][0]['text'] === 'Lucho');
    expect(deliveryRows($n)[0]->provider_message_id)->toBe('wamid.EPPW');
});

it('un aviso crítico llega por WhatsApp aunque la persona apagó WhatsApp; uno no crítico respeta su preferencia (decisión 22/12)', function () {
    deliveryWaLive();
    deliveryWorker($this->uid, true);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.CRIT2']]], 200)]);
    app(AccountsService::class)->withCompany(ANDINAS_ID, fn ($db) => $db->insert(
        "insert into user_notification_prefs (company_id, user_id, channel, event_category, enabled) values (?, ?, 'whatsapp', 'acc', false), (?, ?, 'whatsapp', 'com', false)", [ANDINAS_ID, $this->uid, ANDINAS_ID, $this->uid]));

    $crit = deliveryNotify($this->uid, 'acc.event_registered', 'critical');
    deliveryRun();
    expect(collect(deliveryRows($crit))->firstWhere('channel', 'whatsapp')->status)->toBe('sent');

    // Un aviso de WhatsApp que no es crítico (convocatoria a elecciones) sigue el interruptor de la persona.
    $normal = deliveryNotify($this->uid, 'com.election_called', 'high', 'Convocatoria a elecciones');
    deliveryRun();
    expect(collect(deliveryRows($normal))->firstWhere('channel', 'whatsapp')?->status)->not->toBe('sent');
});
