<?php

// Punto 7 (M-WEB RN-WEB-74): Microsoft 365 / Teams en la agenda de demos, apagado por defecto en Proveedores y claves,
// OAuth v2.0 con tokens cifrados (solo referencia en demo_hosts), creación automática de reunión Teams y desconexión.

use App\Core\Support\FieldCipher;
use App\Modules\WEB\Services\MicrosoftCalendarService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $GLOBALS['sus_tokens'] = [];
    DB::connection('platform')->update("update platform_providers set provider = 'microsoft', mode = 'test', settings = '{}'::jsonb, secret_enc = null where code = 'microsoft'");
});

afterEach(function () {
    // El anfitrión que crea la prueba se da de baja aunque falle a mitad: si queda activo, choca con el de las otras
    // pruebas de demos (un anfitrión activo por usuario). La plataforma no borra anfitriones, los da de baja.
    DB::connection('platform')->update("update demo_hosts set deleted_at = now() where display_name = 'Asesor Teams' and deleted_at is null");
    DB::connection('platform')->update("update platform_providers set provider = 'microsoft', mode = 'test', settings = '{}'::jsonb, secret_enc = null where code = 'microsoft'");
});

it('mantiene Microsoft 365 apagado por defecto y conecta OAuth, crea enlace Teams y desconecta al activarlo', function () {
    $h = authHeaders(tokenFor(ADMIN_EMAIL));
    $admin = DB::selectOne('select id from app_auth_lookup_user(?)', [ADMIN_EMAIL]);
    $adminUser = DB::connection('platform')->selectOne('select id, full_name, email from users where id = ?', [$admin->id]);

    // Crear un anfitrión de demo (si no existe ya para admin).
    $existing = DB::connection('platform')->selectOne('select id from demo_hosts where user_id = ? and deleted_at is null', [$adminUser->id]);
    $hostId = $existing?->id ?? $this->postJson('/api/v1/internal/site/demos/hosts', [
        'user_id' => $adminUser->id,
        'display_name' => 'Asesor Teams',
        'email' => $adminUser->email,
        'is_active' => true,
        'rules' => [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '18:00']],
    ], $h)->assertCreated()->json('data.id');

    // Apagado por defecto: microsoft_ready = false y /microsoft/connect devuelve 409.
    $this->getJson('/api/v1/internal/site/demos', $h)
        ->assertOk()
        ->assertJsonPath('data.hosts.microsoft_ready', false);
    $this->getJson("/api/v1/internal/site/demos/hosts/{$hostId}/microsoft/connect", $h)->assertStatus(409);

    // Activar Microsoft 365 / Teams en Proveedores y claves.
    $this->putJson('/api/v1/internal/providers/microsoft', [
        'provider' => 'microsoft',
        'mode' => 'live',
        'settings' => [
            'tenant_id' => 'common',
            'client_id' => '11111111-2222-3333-4444-555555555555',
        ],
        'secrets' => ['client_secret' => 'ms-secret-demo-999'],
    ], $h)->assertOk()->assertJsonPath('data.live', true);

    $this->getJson('/api/v1/internal/site/demos', $h)
        ->assertOk()
        ->assertJsonPath('data.hosts.microsoft_ready', true);

    // Obtener enlace OAuth v2.0 de Microsoft Entra.
    $connect = $this->getJson("/api/v1/internal/site/demos/hosts/{$hostId}/microsoft/connect", $h)->assertOk();
    $authUrl = (string) $connect->json('data.url');
    expect($authUrl)->toContain('https://login.microsoftonline.com/common/oauth2/v2.0/authorize')
        ->and($authUrl)->toContain('OnlineMeetings.ReadWrite');
    parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $q);
    expect($q['state'] ?? null)->not->toBeEmpty();

    // Simular retorno OAuth (token + id_token con correo) y creación de reunión Teams en Graph.
    $idTokenPayload = rtrim(strtr(base64_encode(json_encode(['email' => 'asesor.teams@empresa.com'])), '+/', '-_'), '=');
    Http::fake([
        'https://login.microsoftonline.com/common/oauth2/v2.0/token' => Http::response([
            'access_token' => 'ms-access-token-123',
            'refresh_token' => 'ms-refresh-token-456',
            'expires_in' => 3600,
            'id_token' => "hdr.{$idTokenPayload}.sig",
        ], 200),
        'https://graph.microsoft.com/v1.0/me/events' => Http::response([
            'id' => 'AAMk-EVENT-1',
            'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/demo-123'],
        ], 201),
    ]);

    $this->get('/api/v1/public/demo/microsoft/callback?'.http_build_query(['code' => 'ms-code-1', 'state' => $q['state']]))
        ->assertRedirect();

    $host = DB::connection('platform')->selectOne('select calendar_provider, calendar_secret_ref from demo_hosts where id = ?', [$hostId]);
    expect($host->calendar_provider)->toBe('microsoft')
        ->and($host->calendar_secret_ref)->toBe('db://demo-calendar/'.$hostId);

    $tok = DB::connection('platform')->selectOne('select provider, account_email, refresh_token_encrypted from demo_calendar_tokens where host_id = ?', [$hostId]);
    expect($tok->provider)->toBe('microsoft')
        ->and($tok->account_email)->toBe('asesor.teams@empresa.com')
        ->and($tok->refresh_token_encrypted)->toStartWith(FieldCipher::PREFIX);

    // Crear evento con enlace Teams automático vía MicrosoftCalendarService.
    $svc = app(MicrosoftCalendarService::class);
    $ev = $svc->upsertEvent((object) [
        'id' => 'demo-1',
        'host_id' => $hostId,
        'company_name' => 'Constructora Andes SAC',
        'full_name' => 'Luis Cliente',
        'email' => 'luis@andes.pe',
        'starts_at' => now()->addDays(2)->toIso8601String(),
        'ends_at' => now()->addDays(2)->addMinutes(30)->toIso8601String(),
        'recording_consent' => true,
        'meeting_provider' => 'teams',
        'calendar_event_ref' => null,
    ], true);
    expect($ev)->toBe(['AAMk-EVENT-1', 'https://teams.microsoft.com/l/meetup-join/demo-123']);

    // Desconectar Microsoft 365 limpia el token y vuelve calendar_provider a none.
    $this->deleteJson("/api/v1/internal/site/demos/hosts/{$hostId}/microsoft", [], $h)->assertNoContent();
    $hostAfter = DB::connection('platform')->selectOne('select calendar_provider, calendar_secret_ref from demo_hosts where id = ?', [$hostId]);
    expect($hostAfter->calendar_provider)->toBe('none')
        ->and($hostAfter->calendar_secret_ref)->toBeNull();
});
