<?php

namespace App\Modules\MRL;

use App\Modules\NOT\Notify;
use Illuminate\Support\Facades\DB;

/**
 * Parámetros legales que cambian de valor (ESC-MRL-03): cuando entra en vigor un valor nuevo del catálogo, se avisa al Jefe SST
 * de cada empresa con el valor anterior y el nuevo. El aviso se cierra al marcarlo revisado (fecha y responsable en la bitácora).
 * Los cálculos siguen usando el valor de la fecha del hecho (LegalParams con $asOf). Solo cuentan los parámetros con base legal.
 */
final class ParameterChanges
{
    /** @return list<object> cambios que entraron en vigor en los últimos $days días, con quién los revisó en esta empresa */
    public static function recent(string $company, int $days = 90): array
    {
        return DB::select(
            "select p.id, p.key, p.description, p.unit, p.value, b.value as before, p.valid_from, p.to_confirm, coalesce(p.legal_reference, n.number) as reference,
                    exists (select 1 from legal_parameters o where o.company_id = ? and o.key = p.key and o.deleted_at is null and o.valid_from <= current_date and (o.valid_to is null or o.valid_to >= current_date)) as has_own,
                    r.occurred_at as reviewed_at, r.note, u.full_name as reviewed_by
               from legal_parameters p
               join lateral (select value from legal_parameters q where q.key = p.key and q.company_id is null and q.deleted_at is null and q.valid_from < p.valid_from order by q.valid_from desc limit 1) b on b.value is distinct from p.value
               left join legal_norms n on n.id = p.legal_norm_id
               left join lateral (select a.occurred_at, a.actor_user_id, a.changes->>'note' as note from audit_logs a where a.company_id = ? and a.entity_type = 'legal_parameters' and a.entity_id = p.id and a.action = 'review'
                                   order by a.occurred_at desc limit 1) r on true
               left join users u on u.id = r.actor_user_id
              where p.company_id is null and p.deleted_at is null and (p.legal_norm_id is not null or p.legal_reference is not null)
                and p.valid_from between (now() at time zone 'America/Lima')::date - ?::int and (now() at time zone 'America/Lima')::date
              order by p.valid_from desc, p.key", [$company, $company, $days]);
    }

    /** Aviso el día en que rige el valor nuevo (con una semana de margen por si la revisión diaria no corrió). */
    public static function daily(string $company): int
    {
        $n = 0;
        $team = null;
        foreach (self::recent($company, 7) as $p) {
            if ($p->reviewed_at) {
                continue;
            }
            $team ??= Notify::roles(['sst_manager']) ?: Notify::roles(['account_admin']);
            $unit = $p->unit ? " {$p->unit}" : '';
            $n += Notify::users($team, 'mrl.parameter_changed', 'MRL', $p->id, 'Cambió un valor legal',
                mb_substr((string) ($p->description ?: $p->key), 0, 220).": antes {$p->before}{$unit}, desde el ".date('d/m/Y', strtotime($p->valid_from))." {$p->value}{$unit}.".($p->has_own ? ' Tu empresa usa su propio valor: revisa si debe cambiar.' : ''),
                '/m/mrl', 'high', 'mrl_param:'.$p->id, $company, true);
        }

        return $n;
    }
}
