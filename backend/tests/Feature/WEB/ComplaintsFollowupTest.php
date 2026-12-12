<?php

// Libro de Reclamaciones: seguimiento con la respuesta (SCR-WEB-18), correo de respuesta con enlace de seguimiento (§10),
// prórroga solo antes del vencimiento (RN-WEB-23) y correo «Reclamo por vencer» sin repetirse (§10).

use App\Modules\WEB\Mail\SiteRequestMail;
use App\Modules\WEB\Services\ComplaintsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

// Las hojas no se borran nunca: todo lo de la conexión 'platform' corre en una transacción que se revierte.
beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    Carbon::setTestNow();
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

function followupForm(): array
{
    return [
        'consumer_full_name' => 'Rosa Seguimiento Díaz',
        'consumer_document_type' => 'DNI',
        'consumer_document_number' => '41234567',
        'consumer_email' => 'rosa@prueba.test',
        'consumer_address' => 'Jr. Lampa 456, Lima',
        'item_type' => 'service',
        'item_description' => 'Suscripción plan Esencial',
        'complaint_type' => 'claim',
        'detail' => 'No me llegó el comprobante del pago.',
        'consumer_request' => 'Que me envíen el comprobante.',
        'privacy_consent' => true,
    ];
}

it('el seguimiento muestra la respuesta y el correo de respuesta trae el enlace de seguimiento', function () {
    Mail::fake();
    $r = $this->postJson('/api/v1/public/complaints', followupForm())->assertCreated()->json('data');
    $status = fn () => $this->postJson('/api/v1/public/complaints/status', ['code' => $r['complaint_code'], 'key' => $r['tracking_key']])->assertOk();
    $status()->assertJsonPath('data.response_text', null);

    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $id = DB::connection('platform')->selectOne('select id from consumer_complaints where complaint_code = ?', [$r['complaint_code']])->id;
    $this->postJson("/api/v1/internal/site/complaints/{$id}/actions", ['action' => 'answer', 'text' => '<p>Te enviamos el <strong>comprobante</strong>.</p><script>alert(1)</script>', 'channel' => 'email'], $h)->assertNoContent();

    $data = $status()->json('data');
    expect($data['status'])->toBe('answered')
        ->and($data['response_text'])->toContain('<strong>comprobante</strong>')
        ->and($data['response_text'])->not->toContain('<script>')
        ->and($data['response_channel'])->toBe('email');
    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo('rosa@prueba.test') && str_starts_with($m->title, 'Respuesta a tu reclamo')
        && str_contains((string) $m->buttonUrl, "/libro-de-reclamaciones/seguimiento?codigo={$r['complaint_code']}"));
    app('auth')->forgetGuards();
});

it('no admite la prórroga cuando el plazo ya venció', function () {
    Mail::fake();
    $code = $this->postJson('/api/v1/public/complaints', followupForm())->json('data.complaint_code');
    $c = DB::connection('platform')->selectOne('select id, response_due_on from consumer_complaints where complaint_code = ?', [$code]);
    $actor = DB::connection('platform')->selectOne('select id from users where email = ?', [ADMIN_EMAIL])->id;

    // Un día después del plazo (el reloj de la prueba; la base además lo impide con su disparador).
    Carbon::setTestNow(Carbon::parse($c->response_due_on, 'America/Lima')->addDay()->setTime(10, 0));
    expect(fn () => app(ComplaintsService::class)->act($c->id, ['action' => 'extend', 'text' => 'Revisión', 'until' => Carbon::parse($c->response_due_on)->addDays(3)->toDateString()], $actor))
        ->toThrow(ValidationException::class, 'ya venció');
    Carbon::setTestNow();
    expect(DB::connection('platform')->selectOne('select status from consumer_complaints where id = ?', [$c->id])->status)->toBe('received');
});

it('avisa por correo el reclamo por vencer al responsable y a los dueños, una sola vez por plazo', function () {
    Mail::fake();
    $code = $this->postJson('/api/v1/public/complaints', followupForm())->json('data.complaint_code');
    DB::connection('platform')->update("update site_settings set complaints_officer_email = 'libro@escudo.test' where singleton and deleted_at is null");
    $owners = array_column(DB::connection('platform')->select("select email from users where is_platform_staff and platform_role = 'owner' and status = 'active' and deleted_at is null"), 'email');

    $service = app(ComplaintsService::class);
    // Con una anticipación mayor que el plazo, la hoja recién registrada ya está «por vencer».
    expect($service->sendDeadlineReminders(60))->toBeGreaterThanOrEqual(1);
    Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo('libro@escudo.test') && $m->title === "Reclamo {$code} por vencer");
    foreach ($owners as $email) {
        Mail::assertSent(SiteRequestMail::class, fn ($m) => $m->hasTo($email) && $m->title === "Reclamo {$code} por vencer");
    }
    $id = DB::connection('platform')->selectOne('select id from consumer_complaints where complaint_code = ?', [$code])->id;
    $events = DB::connection('platform')->select("select event_type, actor_type from complaint_events where consumer_complaint_id = ? and event_type = 'due_soon_notified'", [$id]);
    expect($events)->toHaveCount(1)->and($events[0]->actor_type)->toBe('system');

    // La segunda corrida no repite el aviso para el mismo plazo; sin anticipación no hay nada por vencer.
    Mail::fake();
    $service->sendDeadlineReminders(60);
    Mail::assertNotSent(SiteRequestMail::class, fn ($m) => $m->title === "Reclamo {$code} por vencer");
    expect($service->sendDeadlineReminders(0))->toBe(0);
});
