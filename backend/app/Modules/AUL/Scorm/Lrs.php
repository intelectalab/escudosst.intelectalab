<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Core\Support\SafeHttp;
use App\Core\Tenancy\CompanyContext;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * LRS de la empresa (SCR-AUL-26, ESC-AUL-31): reenvía las declaraciones que recibe el aula, con el mismo identificador, así un reenvío repetido
 * no duplica nada. Una falla del LRS nunca detiene el curso; si se repite, la conexión pasa a «error» y se avisa.
 */
final class Lrs
{
    private const BATCH = 50;

    private const MAX_PER_RUN = 1000;

    public function __construct(private AccountsService $accounts) {}

    public static function connection(): ?object
    {
        return DB::selectOne("select * from lms_connections where deleted_at is null and provider = 'lrs_xapi' order by created_at limit 1");
    }

    /** Todas las empresas con el reenvío activo. @return array{companies: int, sent: int, errors: int} */
    public function run(): array
    {
        $out = ['companies' => 0, 'sent' => 0, 'errors' => 0];
        // La conexión de cada empresa solo se ve dentro de ella.
        foreach (DB::connection('platform')->select("select id from companies where deleted_at is null and status = 'active'") as $c) {
            try {
                $r = $this->accounts->withCompany($c->id, fn () => ($k = self::connection()) && $k->status === 'active' && $k->forward_statements ? self::forward($k, null) : null);
                $out['companies'] += $r ? 1 : 0;
                $out['sent'] += $r['sent'] ?? 0;
                $out['errors'] += ($r['error'] ?? null) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** Envía lo pendiente desde que se activó el reenvío. @return array{sent: int, rejected: int, pending: int, error: ?string} */
    public static function forward(object $k, ?string $actor): array
    {
        $since = (json_decode($k->settings ?: '{}', true) ?: [])['forward_since'] ?? $k->created_at;
        $where = 'forwarded_at is null and forward_error is null and created_at >= ?::timestamptz';
        $sent = $rejected = 0;
        $error = null;
        while ($error === null && $sent + $rejected < self::MAX_PER_RUN) {
            $rows = DB::select("select id, raw_statement from xapi_statements where {$where} order by created_at, id limit ".self::BATCH, [$since]);
            if (! $rows) {
                break;
            }
            try {
                $r = self::post($k, $rows);
                if ($r->successful()) {
                    self::mark($k, array_column($rows, 'id'));
                    $sent += count($rows);

                    continue;
                }
                if (! in_array($r->status(), [400, 409, 413], true)) {
                    throw new RuntimeException(self::explain($r->status()));
                }
                // El LRS no aceptó el grupo: de una en una se sabe cuál, y las demás no esperan.
                foreach ($rows as $row) {
                    $one = self::post($k, [$row]);
                    if ($one->successful() || $one->status() === 409) {   // 409: ya la tenía
                        self::mark($k, [$row->id]);
                        $sent++;
                    } elseif (in_array($one->status(), [400, 413], true)) {
                        DB::update('update xapi_statements set lrs_connection_id = ?, forward_error = ? where id = ?', [$k->id, "El LRS la rechazó (código {$one->status()}).", $row->id]);
                        $rejected++;
                    } else {
                        throw new RuntimeException(self::explain($one->status()));
                    }
                }
            } catch (Throwable $e) {
                $error = self::redact($k, $e->getMessage());
            }
        }
        $pending = (int) DB::selectOne("select count(*) as n from xapi_statements where {$where}", [$since])->n;
        if ($sent || $rejected || $error !== null) {
            self::finish($k, $actor, ['sent' => $sent, 'rejected' => $rejected, 'pending' => $pending], $error);
        }

        return ['sent' => $sent, 'rejected' => $rejected, 'pending' => $pending, 'error' => $error];
    }

    /** Pide una declaración para comprobar la dirección, la versión y la credencial. */
    public static function test(object $k): void
    {
        try {
            $url = self::url($k);
            $r = SafeHttp::for($url, 15)->withHeaders(self::headers($k))->get($url, ['limit' => 1]);
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo conectar con el LRS: '.self::redact($k, $e->getMessage()));
        }
        if (! $r->successful()) {
            throw new RuntimeException(self::explain($r->status()));
        }
        if (! is_array($r->json('statements'))) {
            throw new RuntimeException('La dirección responde, pero no como un LRS. Revisa la ruta de declaraciones.');
        }
    }

    /** @param list<object> $rows */
    private static function post(object $k, array $rows): Response
    {
        $url = self::url($k);
        // Se unen tal como se guardaron: volver a armarlas cambiaría los objetos vacíos.
        $body = '['.implode(',', array_map(fn ($r) => (string) $r->raw_statement, $rows)).']';

        return SafeHttp::for($url, 20)->withHeaders(self::headers($k))->withBody($body, 'application/json')->post($url);
    }

    private static function url(object $k): string
    {
        return rtrim($k->base_url, '/').'/'.ltrim((string) $k->lrs_statements_endpoint, '/');
    }

    /** @return array<string, string> */
    private static function headers(object $k): array
    {
        return ['Authorization' => 'Basic '.base64_encode(FieldCipher::decrypt((string) $k->token_enc)), 'X-Experience-API-Version' => $k->xapi_version ?: Xapi::VERSION, 'Accept' => 'application/json'];
    }

    /** @param list<string> $ids */
    private static function mark(object $k, array $ids): void
    {
        DB::update('update xapi_statements set lrs_connection_id = ?, forwarded_at = now() where id = any(?::uuid[])', [$k->id, '{'.implode(',', $ids).'}']);
    }

    private static function explain(int $status): string
    {
        return match (true) {
            in_array($status, [401, 403], true) => 'El LRS no aceptó el usuario o la contraseña.',
            $status === 404 => 'El LRS no tiene esa dirección. Revisa la ruta de declaraciones.',
            default => "El LRS respondió con el código {$status}.",
        };
    }

    private static function redact(object $k, string $msg): string
    {
        try {
            $secret = explode(':', FieldCipher::decrypt((string) $k->token_enc), 2)[1] ?? '';
            $msg = $secret === '' ? $msg : str_replace($secret, '•••', $msg);
        } catch (Throwable) {
            // sin credencial que ocultar
        }

        return mb_substr($msg, 0, 300);
    }

    /** @param array<string, int> $summary */
    private static function finish(object $k, ?string $actor, array $summary, ?string $error): void
    {
        $settings = json_decode($k->settings ?: '{}', true) ?: [];
        $fails = $settings['fail_count'] = $error !== null && ! $summary['sent'] ? (int) ($settings['fail_count'] ?? 0) + 1 : 0;
        $broken = $fails > 0 && $fails >= (int) LegalParams::number('lms_sync_failure_threshold', 3);
        $result = $error === null ? ($summary['rejected'] ? 'partial' : 'ok') : ($summary['sent'] ? 'partial' : 'failed');
        DB::update("update lms_connections set last_sync_at = now(), last_sync_status = ?, last_error = ?, settings = ?::jsonb, status = case when ? then 'error' else status end where id = ?",
            [$result, $error, json_encode($settings, JSON_UNESCAPED_UNICODE), $broken ? 'true' : 'false', $k->id]);
        DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent) values (?, ?, ?, ?, 'lms_sync', 'AUL', 'lms_connections', ?, ?::jsonb, ?::inet, ?)",
            [$k->company_id, $actor, $actor ? app(CompanyContext::class)->roleCode : null, $actor ? 'user' : 'system', $k->id, json_encode($summary + ['status' => $result, 'error' => $error, 'automatic' => $actor === null], JSON_UNESCAPED_UNICODE),
                $actor ? request()->ip() : null, $actor ? mb_substr((string) request()->userAgent(), 0, 300) : 'escudo:xapi-forward']);
        if (! $broken) {
            return;
        }
        foreach (DB::select("select distinct m.user_id from memberships m join roles r on r.id = m.role_id where m.company_id = ? and m.status = 'active' and m.deleted_at is null and coalesce(r.base_role_code, r.code) in ('account_admin', 'sst_manager')", [$k->company_id]) as $u) {
            DB::insert("insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
                        values (?, 'aul.lms_sync_failed', 'lms_connections', ?, ?, 'Falla el envío al LRS', ?, '/m/aul/declaraciones', 'high', ?) on conflict do nothing",
                [$k->company_id, $k->id, $u->user_id, "El LRS de la empresa falló {$fails} veces seguidas y el envío se detuvo. Los cursos siguen con normalidad. Revisa la dirección y la credencial.", 'aul.lms_sync_failed:'.$k->id.':'.date('Y-m-d').':'.$u->user_id]);
        }
    }
}
