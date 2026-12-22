<?php

namespace App\Modules\SUS\Services;

use App\Core\Auth\FeatureFlags;
use App\Core\Support\LegalParams;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Proceso diario de vencimientos (docs/06 §20, docs/03 §8). Lo corre el programador de tareas
 * (php artisan escudo:subscriptions-daily, todos los días a las 07:00 de Lima).
 *
 *  1. Avisos antes del vencimiento: 5, 3 y 0 días (escudo.subscriptions.reminder_days), por correo y en el sistema.
 *     Cada aviso se envía una sola vez por periodo (queda en audit_logs con su clave).
 *  2. Periodo vencido sin pago: active → past_due, con gracia de N días (escudo.subscriptions.grace_days).
 *     Durante la gracia la empresa sigue trabajando normalmente.
 *  3. Prueba terminada: trialing → trial_expired (solo lectura).
 *  4. Gracia terminada sin pago: past_due → read_only (toda la empresa en solo lectura; exportación disponible).
 *  5. Baja programada al terminar el periodo: pending_cancellation → cancelled (docs/06 §20). La empresa queda en solo
 *     lectura y exportación; companies.data_retention_until = hoy + subscription_cancelled_retention_days (por definir:
 *     sin valor, sin fecha de fin).
 *  6. Fin de retención de una empresa en solo lectura o con la prueba terminada: read_only/trial_expired → cancelled,
 *     cuando pasan subscription_inactive_retention_days (por definir: sin valor no pasa sola).
 *
 * Registrar el pago (SubscriptionService::registerPayment) devuelve la suscripción a active al momento.
 * Es idempotente: correrlo dos veces el mismo día no repite avisos ni cambios.
 */
class RenewalService
{
    public function __construct(
        private readonly SubscriptionNotifier $notifier,
        private readonly AccountsService $accounts,
        private readonly CompanyAnonymizer $anonymizer,
    ) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    /** @return array{reminders: int, past_due: int, trial_expired: int, blocked: int, cancelled: int} */
    public function run(): array
    {
        $summary = ['reminders' => 0, 'past_due' => 0, 'trial_expired' => 0, 'blocked' => 0, 'cancelled' => 0, 'retention_notices' => 0, 'anonymized' => 0];

        // 1. Avisos antes del vencimiento.
        // M-SUS §10: días de aviso del parámetro renewal_notice_days (si no existe, la configuración del servidor).
        $param = json_decode(LegalParams::text('renewal_notice_days', ''), true);
        $days = '{'.implode(',', array_map('intval', is_array($param) && $param ? $param : config('escudo.subscriptions.reminder_days'))).'}';
        foreach ($this->rows("s.status in ('active', 'trialing') and days_left = any(?::int[])", [$days]) as $sub) {
            $kind = $sub->status === 'trialing' ? 'trial_reminder' : 'reminder';
            $key = "{$kind}:{$sub->period_end}:{$sub->days_left}";
            if ($this->alreadySent($sub->id, $key)) {
                continue;
            }
            $this->notifier->notify($sub, $kind, ['end' => $sub->period_end, 'days' => (int) $sub->days_left], $key);
            $this->accounts->audit(null, 'subscription_reminder', 'subscriptions', $sub->id, [
                'account_id' => $sub->account_id, 'company' => $sub->company_name, 'key' => $key, 'days' => (int) $sub->days_left, 'end' => $sub->period_end,
            ]);
            $summary['reminders']++;
        }

        // 2. Periodo vencido: pago pendiente con días de gracia.
        $grace = (int) config('escudo.subscriptions.grace_days');
        foreach ($this->rows("s.status = 'active' and s.current_period_end <= now()") as $sub) {
            $graceUntil = $this->db()->selectOne('select (?::timestamptz + make_interval(days => ?)) as g', [$sub->current_period_end, $grace])->g;
            if ($this->transition($sub, 'past_due', 'subscription_past_due', ['grace_until' => $graceUntil], 'past_due', ['end' => $sub->current_period_end, 'grace_until' => $graceUntil])) {
                $summary['past_due']++;
            }
        }

        // 3. Prueba terminada.
        foreach ($this->rows("s.status = 'trialing' and s.trial_ends_at <= now()") as $sub) {
            if ($this->transition($sub, 'trial_expired', 'subscription_trial_expired', [], 'trial_expired', ['end' => $sub->trial_ends_at])) {
                $summary['trial_expired']++;
            }
        }

        // 4. Gracia terminada sin pago: solo lectura.
        foreach ($this->rows("s.status = 'past_due' and s.grace_until <= now()") as $sub) {
            if ($this->transition($sub, 'read_only', 'subscription_blocked', ['cancel_reason' => 'Pago no registrado al terminar el periodo de gracia'], 'blocked', ['end' => $sub->current_period_end])) {
                $summary['blocked']++;
            }
        }

        // 5. Baja programada: termina el periodo pagado.
        foreach ($this->rows("s.status = 'pending_cancellation' and coalesce(s.cancel_at, s.current_period_end) <= now()") as $sub) {
            if ($this->cancel($sub, 'subscription_cancelled')) {
                $summary['cancelled']++;
            }
        }

        // 6. Fin de retención de una empresa en solo lectura o con la prueba terminada.
        $inactive = LegalParams::number('subscription_inactive_retention_days', -1);
        if ($inactive >= 0) {
            $where = "(s.status = 'read_only' and coalesce(s.grace_until, s.current_period_end) + make_interval(days => ?) <= now())
                      or (s.status = 'trial_expired' and s.trial_ends_at + make_interval(days => ?) <= now())";
            foreach ($this->rows($where, [(int) $inactive, (int) $inactive]) as $sub) {
                if ($this->cancel($sub, 'subscription_retention_ended')) {
                    $summary['cancelled']++;
                }
            }
        }

        // 7 y 8. Fin de la conservación de una empresa cancelada (decisión del 15/12/2026): aviso 30 días antes y, vencida,
        // anonimización (CompanyAnonymizer). Solo si ninguna otra suscripción de la empresa sigue viva.
        $alive = "not exists (select 1 from subscriptions s2 where s2.company_id = s.company_id and s2.deleted_at is null and s2.status <> 'cancelled')";
        foreach ($this->rows("s.status = 'cancelled' and s.data_retention_until is not null and s.anonymized_at is null and s.retention_notice_at is null
                               and s.data_retention_until <= (now() at time zone 'America/Lima')::date + 30 and {$alive}") as $sub) {
            $this->db()->update('update companies set retention_notice_at = now() where id = ? and retention_notice_at is null', [$sub->company_id]);
            $this->notifier->notify($sub, 'retention_notice', ['end' => (string) $sub->data_retention_until, 'retention_until' => (string) $sub->data_retention_until],
                'retention_notice:'.$sub->data_retention_until);
            $this->accounts->audit(null, 'company_retention_notice', 'companies', $sub->company_id, ['company' => $sub->company_name, 'until' => $sub->data_retention_until]);
            $summary['retention_notices']++;
        }
        $done = [];
        foreach ($this->rows("s.status = 'cancelled' and s.data_retention_until is not null and s.anonymized_at is null and s.retention_notice_at is not null
                               and s.retention_notice_at <= now() - interval '30 days'
                               and s.data_retention_until < (now() at time zone 'America/Lima')::date and {$alive}") as $sub) {
            if (isset($done[$sub->company_id])) {
                continue;
            }
            $done[$sub->company_id] = true;
            $counts = $this->anonymizer->run($sub->company_id);
            $this->accounts->audit(null, 'company_anonymized', 'companies', $sub->company_id, ['company' => $sub->company_name, 'until' => $sub->data_retention_until, 'counts' => $counts]);
            $summary['anonymized']++;
        }

        return $summary;
    }

    /** → cancelled: solo lectura y exportación; fecha de fin de la retención si el parámetro tiene valor. */
    private function cancel(object $sub, string $action): bool
    {
        $days = LegalParams::number('subscription_cancelled_retention_days', -1);
        $until = $days >= 0 ? now('America/Lima')->addDays((int) $days)->toDateString() : null;

        // La fecha de fin de la retención se graba en la misma transacción y solo si la baja se aplicó.
        return $this->transition($sub, 'cancelled', $action, ['cancelled_at' => now()->toIso8601String()], 'cancelled',
            ['end' => (string) ($sub->cancel_at ?? $sub->current_period_end ?? $sub->trial_ends_at ?? now()->toIso8601String()), 'retention_until' => $until],
            fn () => $this->db()->update('update companies set data_retention_until = ?::date where id = ?', [$until, $sub->company_id]));
    }

    /**
     * Cambio de estado condicional: solo si la suscripción sigue como se leyó (estado y fechas del periodo). Si entre la
     * lectura y el cambio el Dueño registró un pago o cambió el estado, no se toca ni se avisa. Devuelve si se aplicó.
     */
    private function transition(object $sub, string $status, string $action, array $extra, string $kind, array $data, ?callable $also = null): bool
    {
        $done = $this->db()->transaction(function () use ($sub, $status, $action, $extra, $also) {
            $sets = ['status = ?'];
            $bindings = [$status];
            foreach ($extra as $col => $value) {
                $sets[] = "{$col} = ?";
                $bindings[] = $value;
            }
            array_push($bindings, $sub->id, $sub->status, $sub->current_period_end, $sub->trial_ends_at);
            $n = $this->db()->update('update subscriptions set '.implode(', ', $sets).' where id = ? and status = ?
                                        and current_period_end is not distinct from ?::timestamptz and trial_ends_at is not distinct from ?::timestamptz', $bindings);
            if ($n === 0) {
                return false;
            }
            if ($also) {
                $also();
            }
            $this->db()->select('select refresh_feature_flags(?)', [$sub->company_id]);
            FeatureFlags::forget($sub->company_id);
            $this->accounts->audit(null, $action, 'subscriptions', $sub->id, [
                'account_id' => $sub->account_id,
                'company' => $sub->company_name,
                'before' => ['status' => $sub->status],
                'after' => ['status' => $status] + $extra,
            ]);

            return true;
        });
        if ($done) {
            $this->notifier->notify($sub, $kind, $data, "{$kind}:".substr($data['end'], 0, 10));
        }

        return $done;
    }

    private function alreadySent(string $subscriptionId, string $key): bool
    {
        return (bool) $this->db()->selectOne(
            "select 1 from audit_logs where company_id is null and entity_id = ? and action = 'subscription_reminder' and changes->>'key' = ?",
            [$subscriptionId, $key]
        );
    }

    /** Una suscripción de empresa con los datos de los avisos (para las acciones del cliente). */
    public function row(string $subscriptionId): ?object
    {
        return $this->rows('s.id = ?', [$subscriptionId])[0] ?? null;
    }

    /** Aviso de una acción del cliente sobre su suscripción (baja programada o revertida). */
    public function notifyAction(object $sub, string $kind): void
    {
        $this->notifier->notify($sub, $kind, ['end' => (string) $sub->current_period_end], "{$kind}:".now()->format('YmdHis'));
    }

    /** Suscripciones de empresa con los datos que necesitan los avisos. */
    private function rows(string $where, array $bindings = []): array
    {
        return $this->db()->select(
            "select * from (
                select s.*, p.code as plan_code, p.name as plan_name, coalesce(c.trade_name, c.legal_name) as company_name, a.billing_email,
                       c.data_retention_until, c.retention_notice_at, c.anonymized_at,
                       case when s.status = 'trialing' then s.trial_ends_at else s.current_period_end end as period_end,
                       ((case when s.status = 'trialing' then s.trial_ends_at else s.current_period_end end) at time zone 'America/Lima')::date
                         - (now() at time zone 'America/Lima')::date as days_left
                  from subscriptions s
                  join plans p on p.id = s.plan_id
                  join companies c on c.id = s.company_id and c.deleted_at is null
                  join accounts a on a.id = s.account_id and a.deleted_at is null
                 where s.deleted_at is null and s.company_id is not null and p.code <> 'K'
             ) s where {$where}",
            $bindings
        );
    }
}
