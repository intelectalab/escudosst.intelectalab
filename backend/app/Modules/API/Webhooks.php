<?php

namespace App\Modules\API;

use App\Core\Support\FieldCipher;
use App\Core\Support\SafeHttp;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Webhooks (complemento API): cuando ocurre algo, se encola un envío para cada webhook activo suscrito a ese evento;
 * «php artisan escudo:webhooks» (cada minuto) los envía firmados con HMAC-SHA256 (cabecera X-EscudoSST-Signature)
 * y reintenta con espera creciente; tras 6 intentos fallidos lo abandona y, con 20 fallos seguidos, pausa el webhook.
 * Eventos: event.created, action.created, action.verified, inspection.completed, report.received y, de M-API §12, worker.created,
 * worker.terminated, worker.position_changed,
 * training.certificate_issued y credential.status_changed (este último lleva el estado nuevo en «data»).
 */
final class Webhooks
{
    public const TEST_EVENT = 'webhook.test';

    public const EVENTS = [
        'sst_events' => ['create' => 'event.created'],
        'corrective_actions' => ['create' => 'action.created', 'verified' => 'action.verified'],
        'inspections' => ['completed' => 'inspection.completed'],
        'substandard_reports' => ['create' => 'report.received'],
        // M-TRB §12: alta, cese y cambio de puesto (este se emite desde WorkerRules al cambiar el puesto vigente).
        'workers' => ['create' => 'worker.created', 'terminated' => 'worker.terminated', 'position_changed' => 'worker.position_changed'],
        // Emitido = validado (al crearse ya validado o al validarse después en la bandeja «Por validar»).
        'training_certificates' => ['validated' => 'training.certificate_issued'],
        // Cualquier cambio de estado del fotocheck (lo haga una persona o la reevaluación automática).
        'credentials' => ['*status' => 'credential.status_changed'],
    ];

    /** @return list<string> códigos de evento a los que se puede suscribir un webhook */
    public static function codes(): array
    {
        $out = [];
        foreach (self::EVENTS as $map) {
            array_push($out, ...array_values($map));
        }

        return array_values(array_unique($out));
    }

    /** Encola los envíos de un cambio (lo llama el motor de registros). */
    public static function queue(string $table, string $op, string $id, array $values, ?ConnectionInterface $db = null): void
    {
        $map = self::EVENTS[$table] ?? null;
        if (! $map) {
            return;
        }
        $code = $op === 'create' ? ($map['create'] ?? $map[$values['status'] ?? ''] ?? null)
            : (isset($map['*status']) && array_key_exists('status', $values) ? $map['*status'] : ($map[$values['status'] ?? ''] ?? null));
        if (! $code) {
            return;
        }
        self::emit($code, $table, $id, isset($map['*status']) && $op !== 'create' ? ['status' => $values['status']] : [], $db);
    }

    /** Encola un evento para los webhooks suscritos (data va en el cuerpo si no está vacía). */
    public static function emit(string $code, string $table, string $id, array $data = [], ?ConnectionInterface $db = null): void
    {
        $db ??= DB::connection();
        try {
            // La RLS (FORCE) ya limita webhooks a la empresa del contexto; el filtro explícito es defensa adicional por si la
            // conexión no tuviera app.company_id: sin empresa en el contexto no se encola nada.
            $hooks = $db->select("select id, company_id from webhooks where is_active and deleted_at is null and ? = any(event_codes)
                                     and company_id = nullif(current_setting('app.company_id', true), '')::uuid", [$code]);
        } catch (\Throwable) {
            return;   // sin módulo o sin permiso: no se interrumpe el registro
        }
        foreach ($hooks as $h) {
            $body = ['event' => $code, 'id' => $id, 'table' => $table, 'occurred_at' => now()->toIso8601String()] + ($data ? ['data' => $data] : []);
            $db->insert("insert into webhook_deliveries (company_id, webhook_id, event_code, event_id, request_body, payload_sha256, status, next_retry_at)
                        values (?, ?, ?, ?, ?::jsonb, decode(?, 'hex'), 'pending', now())",
                [$h->company_id, $h->id, $code, $id, json_encode($body), hash('sha256', json_encode($body))]);
        }
    }

    /** Envía lo pendiente de todas las empresas. @return int envíos hechos */
    public static function dispatch(AccountsService $accounts): int
    {
        $companies = DB::connection('platform')->select("select distinct company_id from feature_flags where module_code = 'API' and mode = 'enabled' and deleted_at is null");
        $sent = 0;
        foreach ($companies as $c) {
            $sent += $accounts->withCompany($c->company_id, function (ConnectionInterface $db) {
                $n = 0;
                foreach ($db->select("select d.*, w.target_url, w.secret, w.failure_count from webhook_deliveries d join webhooks w on w.id = d.webhook_id
                                       where d.status = 'pending' and d.deleted_at is null and d.next_retry_at <= now() and w.is_active order by d.created_at limit 50") as $d) {
                    $n++;
                    self::send($db, $d);
                }

                return $n;
            });
        }

        return $sent;
    }

    /**
     * Envía una entrega (fila de webhook_deliveries unida a su webhook: target_url y secret) y guarda el resultado.
     *
     * @return bool si el destino respondió 2xx
     */
    public static function send(ConnectionInterface $db, object $d): bool
    {
        $secret = self::secret($d->secret);
        $body = is_string($d->request_body) ? $d->request_body : json_encode($d->request_body);
        $started = microtime(true);
        try {
            $r = SafeHttp::for($d->target_url, 10)->withHeaders([
                'Content-Type' => 'application/json', 'X-EscudoSST-Event' => $d->event_code, 'X-EscudoSST-Delivery' => $d->id,
                'X-EscudoSST-Signature' => 'sha256='.hash_hmac('sha256', $body, $secret),
            ])->withBody($body, 'application/json')->post($d->target_url);
            $ok = $r->successful();
            $status = $r->status();
            $err = $ok ? null : 'El destino respondió HTTP '.$r->status().'.';   // sin el cuerpo: podría ser de otro servicio
        } catch (\Throwable $e) {
            [$ok, $status, $err] = [false, null, $e instanceof \RuntimeException && ! $e instanceof ConnectionException ? $e->getMessage() : 'No se pudo conectar con el destino.'];
        }
        $ms = (int) ((microtime(true) - $started) * 1000);
        if ($ok) {
            $db->update("update webhook_deliveries set status = 'delivered', delivered_at = now(), response_status = ?, response_ms = ? where id = ?", [$status, $ms, $d->id]);
            $db->update('update webhooks set failure_count = 0 where id = ?', [$d->webhook_id]);
        } elseif ($d->event_code === self::TEST_EVENT) {
            // La prueba no se reintenta ni cuenta para pausar el webhook.
            $db->update("update webhook_deliveries set status = 'failed', response_status = ?, response_ms = ?, error = ?, next_retry_at = null where id = ?", [$status, $ms, $err, $d->id]);
        } else {
            // RN-API-04: reintentos con espera creciente hasta webhook_max_retries; luego la entrega queda abandonada.
            $max = (int) self::param($db, 'webhook_max_retries', 6);
            $next = (int) $d->attempt + 1;
            $abandoned = $next > $max;
            $db->update('update webhook_deliveries set attempt = ?, response_status = ?, response_ms = ?, error = ?,
                           status = ?, next_retry_at = case when ? then null else now() + make_interval(mins => ?::int) end where id = ?',
                [$next, $status, $ms, $err, $abandoned ? 'abandoned' : 'pending', $abandoned ? 'true' : 'false', 2 ** min($next, 8), $d->id]);
            $w = $db->selectOne('update webhooks set failure_count = failure_count + 1, is_active = case when failure_count + 1 >= 20 then false else is_active end,
                           disabled_at = case when failure_count + 1 >= 20 then now() else disabled_at end where id = ? returning name, is_active, failure_count', [$d->webhook_id]);
            // §10: se avisa al administrador de la cuenta cuando una entrega se abandona o el webhook se pausa.
            if ($abandoned || ($w && ! $w->is_active && (int) $w->failure_count === 20)) {
                $title = $abandoned ? 'Webhook: entrega abandonada' : 'Webhook pausado por fallas';
                $body = $abandoned
                    ? "El webhook «{$w?->name}» no pudo entregar el evento {$d->event_code} tras {$max} reintentos ({$err})."
                    : "El webhook «{$w?->name}» se pausó tras 20 fallas seguidas: revisa la dirección de destino y vuelve a activarlo.";
                foreach ($db->select("select distinct m.user_id from memberships m join roles r on r.id = m.role_id
                                       where m.status = 'active' and m.deleted_at is null and coalesce(r.base_role_code, r.code) = 'account_admin'") as $u) {
                    $db->insert("insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
                                 values (?, ?, 'API', ?, ?, ?, ?, ?, 'high', ?) on conflict do nothing",
                        [$d->company_id, $abandoned ? 'api.delivery_abandoned' : 'api.webhook_paused', $d->webhook_id, $u->user_id, $title, mb_substr($body, 0, 500),
                            '/m/api?t=webhooks&open='.$d->webhook_id, ($abandoned ? 'api.abandoned:'.$d->id : 'api.paused:'.$d->webhook_id.':'.date('Y-m-d')).':'.$u->user_id]);
                }
            }
        }

        return $ok;
    }

    /**
     * «Enviar prueba» (SCR-API-02): registra una entrega con el evento webhook.test y la envía en el momento.
     *
     * @return array{id: string, status: string, response_status: ?int, error: ?string}
     */
    public static function test(object $webhook): array
    {
        $eventId = (string) Str::uuid7();
        $body = json_encode(['event' => self::TEST_EVENT, 'id' => $eventId, 'table' => 'webhooks', 'occurred_at' => now()->toIso8601String()]);
        $id = DB::selectOne("insert into webhook_deliveries (company_id, webhook_id, event_code, event_id, request_body, payload_sha256, status, next_retry_at)
                             values (?, ?, ?, ?, ?::jsonb, decode(?, 'hex'), 'pending', null) returning id",
            [$webhook->company_id, $webhook->id, self::TEST_EVENT, $eventId, $body, hash('sha256', $body)])->id;
        $d = DB::selectOne('select d.*, w.target_url, w.secret from webhook_deliveries d join webhooks w on w.id = d.webhook_id where d.id = ?', [$id]);
        self::send(DB::connection(), $d);
        $r = DB::selectOne('select id, status, response_status, error from webhook_deliveries where id = ?', [$id]);

        return ['id' => $r->id, 'status' => $r->status, 'response_status' => $r->response_status, 'error' => $r->error];
    }

    /** El secreto de firma se guarda cifrado; los creados antes de este cambio, en claro. */
    public static function secret(string $stored): string
    {
        try {
            return FieldCipher::decrypt($stored);
        } catch (\Throwable) {
            return $stored;
        }
    }

    private static function param(ConnectionInterface $db, string $key, int $default): int
    {
        $v = $db->selectOne('select value from legal_parameters where key = ? and deleted_at is null and valid_from <= current_date and (valid_to is null or valid_to >= current_date)
                               order by company_id nulls last, valid_from desc limit 1', [$key]);

        return is_numeric($v->value ?? null) ? (int) $v->value : $default;
    }
}
