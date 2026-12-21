<?php

// Puntos 2 y 3 (M-POL): observaciones del Comité SST sobre la Política SST (pol.sst_policies.comment + policy_comments
// con RLS por empresa) y limpieza HTML en plantillas de certificados (body_template).

use App\Core\Support\RichText;
use App\Modules\USR\Mail\AccountInvitationMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    $GLOBALS['pol_comment_emails'] = [];
    Mail::fake();
});

afterEach(function () {
    DB::rollBack();
    $platform = DB::connection('pgsql_owner');
    foreach ($GLOBALS['pol_comment_emails'] as $email) {
        $u = $platform->selectOne('select id from users where lower(email) = ?', [$email]);
        if ($u) {
            $platform->delete('delete from personal_access_tokens where tokenable_id = ?', [$u->id]);
            $platform->delete('delete from users where id = ?', [$u->id]);
        }
    }
});

it('permite al Comité SST comentar una Política SST en revisión, avisa al Jefe SST y respeta RLS', function () {
    $h = fn () => authHeaders(tokenFor(CORPORATIVO_EMAIL), HUAYLAS_ID);

    // Invitar un miembro del Comité SST.
    $committeeEmail = 'comite.pol.'.Str::lower(Str::random(6)).'@escudo.test';
    $GLOBALS['pol_comment_emails'][] = $committeeEmail;
    $this->postJson('/api/v1/company/users', [
        'email' => $committeeEmail,
        'full_name' => 'Lucía Comité',
        'role_code' => 'committee_member',
    ], $h())->assertCreated();

    $url = null;
    Mail::assertSent(AccountInvitationMail::class, function ($m) use (&$url) {
        $url = $m->url;

        return true;
    });
    $this->postJson('/api/v1/auth/invitations/'.basename((string) $url).'/accept', [
        'password' => DEMO_PASSWORD,
        'password_confirmation' => DEMO_PASSWORD,
    ])->assertOk();
    $ch = fn () => authHeaders(tokenFor($committeeEmail), HUAYLAS_ID);

    // Crear borrador de Política SST y pasarlo a revisión.
    $principles = $this->getJson('/api/v1/pol/overview', $h())->assertOk()->json('data.principles');
    $polId = $this->postJson('/api/v1/records/POL/sst_policies', [
        'title' => 'Política SST 2026 (Borrador)',
        'content_html' => '<p>Compromiso SST de prueba</p>',
        'principles_checklist' => $principles,
    ], $h())->assertCreated()->json('data.id');

    $this->patchJson("/api/v1/records/POL/sst_policies/{$polId}", [
        'status' => 'in_review',
    ], $h())->assertOk();

    // El miembro del Comité SST tiene can_comment = true y puede registrar observaciones.
    $this->getJson('/api/v1/pol/overview', $ch())
        ->assertOk()
        ->assertJsonPath('data.can_comment', true);

    $this->postJson("/api/v1/pol/policies/{$polId}/comments", [
        'body' => 'Sugerimos precisar el compromiso con contratistas en el punto 2.',
    ], $ch())
        ->assertCreated()
        ->assertJsonPath('data.author_role', 'Comité SST');

    // Las observaciones se listan correctamente.
    $list = $this->getJson("/api/v1/pol/policies/{$polId}/comments", $h())->assertOk()->json('data');
    expect($list)->toHaveCount(1)
        ->and($list[0]['body'])->toContain('contratistas');

    // El Jefe SST recibió la notificación en la app.
    $sstUser = DB::selectOne('select id from app_auth_lookup_user(?)', [CORPORATIVO_EMAIL])->id;
    \App\Core\Tenancy\DbContext::setCompany(HUAYLAS_ID);
    $notif = DB::selectOne(
        "select event_code from notifications where recipient_user_id = ? and subject_id = ? and event_code = 'pol.comment_added'",
        [$sstUser, $polId]
    );
    expect($notif)->not->toBeNull();

    // Otra empresa (Andinas) no puede ver ni comentar la política de Huaylas (RLS).
    $otherH = authHeaders(tokenFor(PROFESIONAL_EMAIL), ANDINAS_ID);
    $this->getJson("/api/v1/pol/policies/{$polId}/comments", $otherH)->assertStatus(404);
    $this->postJson("/api/v1/pol/policies/{$polId}/comments", ['body' => 'Intento externo'], $otherH)->assertStatus(404);

    // RichText reconoce body_template como campo enriquecido (editor Word en plantillas de certificado).
    expect(RichText::isRichField('body_template'))->toBeTrue()
        ->and(RichText::clean('<p><strong>Certificado</strong><script>alert(1)</script></p>'))->not->toContain('<script>');
});
