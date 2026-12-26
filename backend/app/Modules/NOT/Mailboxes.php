<?php

namespace App\Modules\NOT;

use App\Core\Support\BusinessDays;
use App\Core\Support\CompanySettings;
use App\Core\Support\LegalParams;
use Illuminate\Support\Facades\DB;

/**
 * Casillas electrónicas oficiales (ESC-NOT-03, D.S. 004-2024-TR): lo que llega a la casilla se da por notificado el día que
 * ingresa, no cuando se lee. La empresa indica qué casillas tiene y quién las revisa (DA-61; sin designar, el administrador
 * de cuenta). Cada día hábil se le recuerda; si el día cierra sin revisión, se avisa a gerencia y sale en el tablero.
 * El sistema no entra a las casillas. Cada revisión es una fila de la bitácora (audit_logs), que no se puede cambiar.
 */
final class Mailboxes
{
    public const REVIEW = 'not.mailbox_review';

    public const MISSED = 'not.mailbox_missed';

    /** @return list<string> casillas que la empresa indicó */
    public static function names(?string $company = null): array
    {
        return CompanySettings::value('electronic_mailboxes', $company) ?? [];
    }

    /** Quiénes reciben el recordatorio: el designado, si sigue activo en la empresa; si no, los administradores de cuenta. @return list<string> */
    public static function responsibles(string $company): array
    {
        $id = CompanySettings::value('mailbox_responsible_user_id', $company);
        if ($id && self::members($company, null, $id)) {
            return [$id];
        }

        return self::members($company, 'account_admin');
    }

    /** @return list<string> */
    public static function members(string $company, ?string $role, ?string $user = null): array
    {
        return array_column(DB::select(
            "select distinct m.user_id from memberships m join roles r on r.id = m.role_id
              where m.company_id = ? and m.status = 'active' and m.deleted_at is null and not m.is_support_session
                and (?::text is null or coalesce(r.base_role_code, r.code) = ?) and (?::uuid is null or m.user_id = ?::uuid)", [$company, $role, $role, $user, $user]), 'user_id');
    }

    /** Última revisión registrada de ese día (hora de Lima), o null. */
    public static function reviewOf(string $company, string $day): ?object
    {
        return DB::selectOne(
            "select a.occurred_at, u.full_name as user_name from audit_logs a left join users u on u.id = a.actor_user_id
              where a.company_id = ? and a.entity_type = 'electronic_mailboxes' and a.action = 'mailbox_reviewed'
                and a.occurred_at >= (?::date::timestamp at time zone 'America/Lima') and a.occurred_at < ((?::date + 1)::timestamp at time zone 'America/Lima')
              order by a.occurred_at desc limit 1", [$company, $day, $day]);
    }

    /** Último día hábil ya cerrado que quedó sin revisar (Y-m-d); null si se revisó o si las casillas se configuraron después. */
    public static function missed(string $company, ?string $today = null): ?string
    {
        if (self::names($company) === []) {
            return null;
        }
        $day = BusinessDays::before($today ?? now('America/Lima')->format('Y-m-d'));
        $since = DB::selectOne("select min(created_at at time zone 'America/Lima')::date as d from legal_parameters where company_id = ? and key = 'electronic_mailboxes'", [$company])?->d;

        return $since && $since <= $day && ! self::reviewOf($company, $day) ? $day : null;
    }

    /** Recordatorio del día hábil y escalamiento del día anterior sin revisión (lo llama SstAlerts cada hora). */
    public static function daily(string $company, array $rules, ?\DateTimeInterface $now = null): int
    {
        $names = self::names($company);
        if ($names === []) {
            return 0;
        }
        $now ??= now('America/Lima');
        $today = $now->format('Y-m-d');
        $list = implode(', ', $names);
        $n = 0;
        $hour = CompanySettings::value('mailbox_reminder_hour', $company) ?? (int) LegalParams::number('digest_hour', 7);
        if (($rules[self::REVIEW]['active'] ?? true) && BusinessDays::is($now) && (int) $now->format('G') >= $hour && ! self::reviewOf($company, $today)) {
            $n += Notify::users([...self::responsibles($company), ...self::extra($company, $rules, self::REVIEW)], self::REVIEW, 'NOT', $company, 'Revisa hoy las casillas electrónicas',
                "Entra a: {$list}. Lo que llega se da por notificado ese mismo día, aunque nadie lo abra. Luego registra la revisión.", '/m/not?casillas=1', 'high', self::REVIEW.':'.$today, $company, true);
        }
        if (($rules[self::MISSED]['active'] ?? true) && ($day = self::missed($company, $today))) {
            $boss = isset($rules[self::MISSED]['roles']) ? self::extra($company, $rules, self::MISSED) : self::members($company, 'management');
            $n += Notify::users($boss ?: self::members($company, 'account_admin'), self::MISSED, 'NOT', $company, 'Nadie revisó las casillas electrónicas',
                'El '.date('d/m/Y', strtotime($day))." cerró sin registrar la revisión de: {$list}. Puede haber plazos corriendo.", '/m/not?casillas=1', 'critical', self::MISSED.':'.$day, $company, true);
        }

        return $n;
    }

    /** Roles que la empresa agregó en la regla del aviso. @return list<string> */
    private static function extra(string $company, array $rules, string $event): array
    {
        return array_merge([], ...array_map(fn ($r) => self::members($company, $r), $rules[$event]['roles'] ?? []));
    }
}
