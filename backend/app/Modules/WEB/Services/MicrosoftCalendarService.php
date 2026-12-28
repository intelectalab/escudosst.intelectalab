<?php

namespace App\Modules\WEB\Services;

use App\Core\Auth\PlatformAccess;
use App\Core\Contracts\MailChannel;
use App\Core\Support\FieldCipher;
use App\Core\Support\Providers;
use App\Modules\WEB\Mail\SiteRequestMail;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Microsoft 365 / Outlook Calendar y Microsoft Teams para la agenda de demos (M-WEB RN-WEB-74 / Punto 7).
 *
 * Apagado por defecto hasta que la dueña cargue Client ID y Client Secret en Panel › Proveedores y claves
 * (Microsoft 365 / Teams) y cambie el modo a «Activo».
 * Cada anfitrión conecta su propia cuenta Microsoft por OAuth; el token se guarda cifrado en demo_calendar_tokens
 * y demo_hosts solo guarda la referencia (db://demo-calendar/{host_id}).
 */
class MicrosoftCalendarService
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0/me/events';

    private const SCOPES = 'Calendars.ReadWrite OnlineMeetings.ReadWrite offline_access openid email User.Read';

    public const REFRESH_FAILED = 'Microsoft 365 rechazó el permiso del calendario (puede haber vencido). Vuelve a conectarlo.';

    public function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    public function configured(): bool
    {
        return filled($this->clientId()) && filled($this->clientSecret());
    }

    private function clientId(): ?string
    {
        return Providers::value('microsoft', 'client_id', config('escudo.microsoft.client_id'));
    }

    private function clientSecret(): ?string
    {
        return Providers::value('microsoft', 'client_secret', config('escudo.microsoft.client_secret'));
    }

    private function tenantId(): string
    {
        return trim((string) Providers::value('microsoft', 'tenant_id', config('escudo.microsoft.tenant_id', 'common'))) ?: 'common';
    }

    private function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/public/demo/microsoft/callback';
    }

    /** Enlace OAuth v2.0 de Microsoft Entra para que el anfitrión autorice su calendario y Teams. */
    public function authUrl(string $hostId, string $userId): string
    {
        $state = FieldCipher::encrypt(json_encode(['h' => $hostId, 'u' => $userId, 'x' => time() + 900]));
        $tenant = rawurlencode($this->tenantId());

        return "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/authorize?".http_build_query([
            'client_id' => $this->clientId(),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'response_mode' => 'query',
            'scope' => self::SCOPES,
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    /** Intercambia el código OAuth y guarda los tokens cifrados del anfitrión. */
    public function handleCallback(string $code, string $state): string
    {
        $s = json_decode(FieldCipher::decrypt($state), true);
        if (! is_array($s) || ($s['x'] ?? 0) < time()) {
            throw new \RuntimeException('El enlace para conectar venció. Vuelve a intentarlo desde el panel.');
        }
        $tenant = rawurlencode($this->tenantId());
        $r = Http::asForm()->timeout(15)->post("https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token", [
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
            'scope' => self::SCOPES,
        ]);
        if (! $r->successful() || ! $r->json('refresh_token')) {
            throw new \RuntimeException('Microsoft 365 no entregó el permiso. Revisa que aceptaste el acceso al calendario.');
        }
        $email = $this->emailFromIdToken((string) $r->json('id_token'));
        $hostId = $s['h'];
        $db = $this->db();
        $db->transaction(function () use ($db, $hostId, $r, $email, $s) {
            $db->delete('delete from demo_calendar_tokens where host_id = ?', [$hostId]);
            $db->insert(
                "insert into demo_calendar_tokens (host_id, provider, account_email, refresh_token_encrypted, access_token_encrypted, access_expires_at) values (?, 'microsoft', ?, ?, ?, now() + make_interval(secs => ?))",
                [$hostId, $email, FieldCipher::encrypt((string) $r->json('refresh_token')), FieldCipher::encrypt((string) $r->json('access_token')), max(60, (int) $r->json('expires_in', 3600) - 60)]
            );
            $db->update("update demo_hosts set calendar_provider = 'microsoft', calendar_secret_ref = ?, updated_by = ?, updated_at = now() where id = ?", ['db://demo-calendar/'.$hostId, $s['u'], $hostId]);
        });

        return $hostId;
    }

    public function disconnect(string $hostId): void
    {
        $this->db()->delete("delete from demo_calendar_tokens where host_id = ? and provider = 'microsoft'", [$hostId]);
        $this->db()->update("update demo_hosts set calendar_provider = 'none', calendar_secret_ref = null where id = ? and calendar_provider = 'microsoft'", [$hostId]);
    }

    public function connected(?string $hostId): bool
    {
        return $hostId && $this->configured() && (bool) $this->db()->selectOne("select 1 from demo_calendar_tokens where host_id = ? and provider = 'microsoft'", [$hostId]);
    }

    /** Crea o actualiza el evento en Outlook Calendar (y genera enlace de Teams cuando $withTeams es true). */
    public function upsertEvent(object $m, bool $withTeams): ?array
    {
        $token = $this->accessToken($m->host_id);
        if (! $token) {
            return null;
        }
        $body = [
            'subject' => 'Demo EscudoSST · '.$m->company_name,
            'body' => [
                'contentType' => 'Text',
                'content' => "Demo de EscudoSST con {$m->full_name} ({$m->company_name}).\nGrabación: ".($m->recording_consent ? 'autorizada por el visitante.' : 'NO autorizada: no grabar.')."\nGestiona la cita en el panel de la plataforma.",
            ],
            'start' => ['dateTime' => Carbon::parse($m->starts_at)->timezone('America/Lima')->format('Y-m-d\TH:i:s'), 'timeZone' => 'SA Pacific Standard Time'],
            'end' => ['dateTime' => Carbon::parse($m->ends_at)->timezone('America/Lima')->format('Y-m-d\TH:i:s'), 'timeZone' => 'SA Pacific Standard Time'],
            'attendees' => [['emailAddress' => ['address' => $m->email, 'name' => $m->full_name], 'type' => 'required']],
        ];
        if ($withTeams && $m->meeting_provider === 'teams') {
            $body['isOnlineMeeting'] = true;
            $body['onlineMeetingProvider'] = 'teamsForBusiness';
        }
        try {
            $r = $m->calendar_event_ref
                ? Http::withToken($token)->timeout(15)->patch(self::GRAPH.'/'.rawurlencode($m->calendar_event_ref), $body)
                : Http::withToken($token)->timeout(15)->post(self::GRAPH, $body);
        } catch (\Throwable) {
            $this->fail($m->host_id, 'No se pudo conectar con Microsoft 365.');

            return null;
        }
        if (! $r->successful()) {
            $this->fail($m->host_id, 'Microsoft 365 respondió '.$r->status().' al guardar la demo.');

            return null;
        }
        $this->db()->update('update demo_calendar_tokens set last_error = null where host_id = ?', [$m->host_id]);
        $joinUrl = $r->json('onlineMeeting.joinUrl') ?? $r->json('onlineMeetingUrl') ?? null;

        return [(string) $r->json('id'), is_string($joinUrl) && str_starts_with($joinUrl, 'https://') ? $joinUrl : null];
    }

    /** Filtra horarios que chocan con eventos ocupados en el calendario Microsoft 365 del anfitrión. */
    public function filterBusy(array $slots): array
    {
        if (! $slots || ! $this->configured()) {
            return $slots;
        }
        $hosts = array_values(array_unique(array_map(fn ($s) => $s->host_id, $slots)));
        $connected = collect($this->db()->select("select host_id from demo_calendar_tokens where provider = 'microsoft'"))->pluck('host_id')->intersect($hosts)->all();
        if (! $connected) {
            return $slots;
        }
        $from = Carbon::parse(min(array_map(fn ($s) => $s->starts_at, $slots)))->startOfDay();
        $to = Carbon::parse(max(array_map(fn ($s) => $s->ends_at, $slots)))->endOfDay();
        $busy = [];
        foreach ($connected as $h) {
            $busy[$h] = $this->busy($h, $from, $to);
        }

        return array_values(array_filter($slots, function ($s) use ($busy) {
            foreach ($busy[$s->host_id] ?? [] as [$b0, $b1]) {
                if (strtotime($s->starts_at) < $b1 && strtotime($s->ends_at) > $b0) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** Intervalos ocupados [inicio, fin] en segundos del calendario Microsoft 365 del anfitrión (caché 5 min). */
    public function busy(string $hostId, Carbon $from, Carbon $to): array
    {
        return Cache::remember("ms365-busy:{$hostId}:".$from->timestamp.':'.$to->timestamp, 300, function () use ($hostId, $from, $to) {
            $token = $this->accessToken($hostId);
            if (! $token) {
                return [];
            }
            try {
                $r = Http::withToken($token)
                    ->withHeaders(['Prefer' => 'outlook.timezone="UTC"'])
                    ->timeout(10)
                    ->get('https://graph.microsoft.com/v1.0/me/calendarView', [
                        'startDateTime' => $from->copy()->utc()->toIso8601String(),
                        'endDateTime' => $to->copy()->utc()->toIso8601String(),
                        '$select' => 'start,end,showAs,isCancelled',
                    ]);
            } catch (\Throwable) {
                return [];
            }
            if (! $r->successful()) {
                return [];
            }
            $out = [];
            foreach ($r->json('value', []) as $ev) {
                if (! empty($ev['isCancelled']) || ($ev['showAs'] ?? 'busy') === 'free') {
                    continue;
                }
                $s = strtotime((string) ($ev['start']['dateTime'] ?? '').' UTC');
                $e = strtotime((string) ($ev['end']['dateTime'] ?? '').' UTC');
                if ($s && $e && $e > $s) {
                    $out[] = [$s, $e];
                }
            }

            return $out;
        });
    }

    public function deleteEvent(object $m): void
    {
        if (! $m->calendar_event_ref || ! $m->host_id || ! ($token = $this->accessToken($m->host_id))) {
            return;
        }
        try {
            Http::withToken($token)->timeout(15)->delete(self::GRAPH.'/'.rawurlencode($m->calendar_event_ref));
        } catch (\Throwable) {
            $this->fail($m->host_id, 'No se pudo quitar la demo del calendario de Microsoft 365.');
        }
    }

    private function accessToken(string $hostId): ?string
    {
        $t = $this->db()->selectOne("select * from demo_calendar_tokens where host_id = ? and provider = 'microsoft'", [$hostId]);
        if (! $t) {
            return null;
        }
        if ($t->access_token_encrypted && $t->access_expires_at && Carbon::parse($t->access_expires_at)->isFuture()) {
            return FieldCipher::decrypt($t->access_token_encrypted);
        }
        $tenant = rawurlencode($this->tenantId());
        $r = Http::asForm()->timeout(15)->post("https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token", [
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'refresh_token' => FieldCipher::decrypt($t->refresh_token_encrypted),
            'grant_type' => 'refresh_token',
            'scope' => self::SCOPES,
        ]);
        if (! $r->successful()) {
            $this->fail($hostId, self::REFRESH_FAILED);
            if ($t->last_error !== self::REFRESH_FAILED) {
                $this->mailDisconnected($hostId);
            }

            return null;
        }
        $this->db()->update(
            'update demo_calendar_tokens set access_token_encrypted = ?, refresh_token_encrypted = coalesce(?, refresh_token_encrypted), access_expires_at = now() + make_interval(secs => ?), last_error = null, updated_at = now() where host_id = ?',
            [
                FieldCipher::encrypt((string) $r->json('access_token')),
                $r->json('refresh_token') ? FieldCipher::encrypt((string) $r->json('refresh_token')) : null,
                max(60, (int) $r->json('expires_in', 3600) - 60),
                $hostId,
            ]
        );

        return (string) $r->json('access_token');
    }

    private function emailFromIdToken(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        $payload = isset($parts[1]) ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
        if (! is_array($payload)) {
            return null;
        }
        $email = $payload['email'] ?? $payload['preferred_username'] ?? null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function mailDisconnected(string $hostId): void
    {
        try {
            $h = $this->db()->selectOne('select display_name, email from demo_hosts where id = ?', [$hostId]);
            $s = json_decode($this->db()->selectOne('select public_site_settings() as s')->s, true);
            $to = array_filter(array_unique([$h?->email, ...PlatformAccess::mailTo([$s['sales_email'] ?? null, $s['contact_email'] ?? null], 'site_sales')]));
            $site = rtrim((string) config('escudo.frontend_url'), '/');
            foreach ($to as $email) {
                app(MailChannel::class)->send($email, new SiteRequestMail(
                    $email === $h?->email ? (explode(' ', trim((string) $h->display_name))[0] ?: 'Hola') : 'equipo',
                    'Se desconectó el calendario de Microsoft 365',
                    'Microsoft 365 ya no acepta el permiso del calendario. Mientras no se vuelva a conectar, las demos no se guardan en Outlook ni se crea el enlace de Teams automáticamente.',
                    [['Anfitrión', $h?->display_name ?? 'Sin nombre']],
                    'Entra a la agenda de demos y vuelve a conectar Microsoft 365 / Teams.', 'Ir a la agenda', $site.'/plataforma/sitio/agenda'
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar desconexión de Microsoft 365', ['error' => $e->getMessage()]);
        }
    }

    private function fail(string $hostId, string $msg): void
    {
        $this->db()->update('update demo_calendar_tokens set last_error = ?, updated_at = now() where host_id = ?', [$msg, $hostId]);
        Log::warning('Microsoft 365 Calendar: '.$msg, ['host' => $hostId]);
    }
}
