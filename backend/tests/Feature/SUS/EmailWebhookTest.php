<?php

// Avisos del proveedor de correo (Elastic Email y sus marcas): rebote permanente, queja y baja llegan por el webhook con
// clave en la dirección, se guardan una vez por correo, sacan al correo del boletín y el Dueño los puede quitar.

use App\Core\Support\EmailSuppressions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->beginTransaction();
});

afterEach(function () {
    DB::connection('pgsql')->rollBack(0);
    DB::connection('platform')->rollBack(0);
});

it('guarda rebotes permanentes, quejas y bajas; ignora rebotes temporales y otra clave', function () {
    $url = '/api/v1/webhooks/email/'.EmailSuppressions::token();
    $this->get('/api/v1/webhooks/email/'.str_repeat('a', 40).'?to=x@y.com&status=Error&category=NoMailbox')->assertNotFound();

    $this->get($url.'?to=Nadie@Ejemplo.com&status=Error&category=NoMailbox&messageid=m-1')->assertOk();
    $this->get($url.'?to=nadie@ejemplo.com&status=Error&category=NoMailbox')->assertOk();
    $this->get($url.'?to=lleno@ejemplo.com&status=Error&category=Throttled')->assertOk();
    $this->get($url.'?to=abrio@ejemplo.com&status=Opened')->assertOk();
    $this->postJson($url, ['to' => 'queja@ejemplo.com', 'status' => 'AbuseReport'])->assertOk();

    $db = DB::connection('platform');
    $rows = collect($db->select('select email, reason, events, provider_message_id from email_suppressions where email like ?', ['%@ejemplo.com']))->keyBy('email');
    expect($rows->keys()->sort()->values()->all())->toBe(['nadie@ejemplo.com', 'queja@ejemplo.com'])
        ->and($rows['nadie@ejemplo.com']->reason)->toBe('bounce')->and((int) $rows['nadie@ejemplo.com']->events)->toBe(2)
        ->and($rows['nadie@ejemplo.com']->provider_message_id)->toBe('m-1')
        ->and($rows['queja@ejemplo.com']->reason)->toBe('complaint');
});

it('una baja o queja da de baja al suscriptor y el boletín no envía a correos con aviso', function () {
    $db = DB::connection('platform');
    $db->insert("insert into newsletter_subscribers (email, topics_json, status, confirmed_at, unsubscribe_token_hash) values ('baja@ejemplo.com', '[]', 'confirmed', now(), sha256('a')), ('rebote@ejemplo.com', '[]', 'confirmed', now(), sha256('b'))");
    $url = '/api/v1/webhooks/email/'.EmailSuppressions::token();
    $this->get($url.'?to=baja@ejemplo.com&status=Unsubscribed')->assertOk();
    $this->get($url.'?to=rebote@ejemplo.com&status=Error&category=NoMailbox')->assertOk();

    expect($db->selectOne("select status from newsletter_subscribers where email = 'baja@ejemplo.com'")->status)->toBe('unsubscribed')
        ->and($db->selectOne("select status from newsletter_subscribers where email = 'rebote@ejemplo.com'")->status)->toBe('confirmed');
    // La consulta de destinatarios del boletín deja fuera al correo con rebote.
    expect($db->selectOne("select count(*) as n from newsletter_subscribers n where n.email = 'rebote@ejemplo.com' and n.status = 'confirmed'
        and not exists (select 1 from email_suppressions x where x.email = n.email and x.cleared_at is null)")->n)->toBe(0);
});

it('el panel muestra la dirección y la lista; solo el Dueño quita un correo y queda en auditoría', function () {
    $this->get('/api/v1/webhooks/email/'.EmailSuppressions::token().'?to=quitar@ejemplo.com&status=Error&category=NoMailbox')->assertOk();
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $list = $this->getJson('/api/v1/internal/providers/email/suppressions', $h)->assertOk()->json('data');
    expect($list['url'])->toEndWith('/api/v1/webhooks/email/'.EmailSuppressions::token());
    $id = collect($list['items'])->firstWhere('email', 'quitar@ejemplo.com')['id'];
    $email = collect($this->getJson('/api/v1/internal/providers', $h)->json('data'))->firstWhere('code', 'email');
    expect($email['webhook_url'])->toBe($list['url']);

    $this->postJson("/api/v1/internal/providers/email/suppressions/{$id}/clear", [], $h)->assertOk();
    expect(collect($this->getJson('/api/v1/internal/providers/email/suppressions', $h)->json('data.items'))->firstWhere('email', 'quitar@ejemplo.com'))->toBeNull();
    expect(DB::connection('platform')->selectOne("select count(*) as n from audit_logs where action = 'email_suppression_cleared' and entity_id = ?", [$id])->n)->toBe(1);
});
