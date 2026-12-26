<?php

namespace App\Modules\DSH\Services;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Support\LegalParams;
use App\Modules\REC\AuditorWorkspace;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Support\Facades\DB;

/**
 * Bloque «role» de GET /dsh/home: lo que cada rol necesita ver hoy, con los registros reales de la empresa activa.
 *
 *  area_lead            people (quién puede trabajar hoy), talk (charla de hoy), week (lo que le toca en 7 días)
 *  sst_supervisor       route (recorrido de hoy), blocked (quién no puede entrar), reports (avisos sin responsable)
 *  occupational_doctor  appointments, conclusions (resultados que esperan aptitud), returns, due
 *  health_staff         schedule (por citar), certificates (descansos), appointments, clinic (resultados que no llegan)
 *  committee_member     meeting (próxima reunión), agreements
 *  management           status (cifras del mes), attention (área con más reportes)
 *  sst_manager, account_admin   due, report (aviso sin responder), areas (correcciones por área), asked (pedidos del auditor)
 *  external_auditor     access, progress, requests, contact, notes
 *  hr                   starters (quién empieza), absent (quién no está hoy), risst (sin cargo firmado), sctr
 *
 * Cada bloque viene en null si el rol no tiene el permiso de lectura o el módulo no está activo, y se recorta por la sede y
 * el área de la membresía. Nunca lleva diagnóstico, motivo del descanso ni restricciones: solo fechas y si falta el examen.
 */
final class RoleHome
{
    /** Personas cuyo fotocheck se evalúa en vivo en una carga del inicio; el resto se ve en Fotochecks. */
    private const LIVE_PEOPLE = 40;

    private const EXAMS = ['pre_employment' => 'Examen de ingreso', 'periodic' => 'Examen periódico', 'exit' => 'Examen de retiro',
        'return_to_work' => 'Examen de regreso al trabajo', 'position_change' => 'Examen por cambio de puesto', 'exposure' => 'Examen por exposición', 'other' => 'Examen médico'];

    private string $today;

    public function __construct(private readonly string $userId, private readonly ?string $site = null)
    {
        $this->today = now('America/Lima')->toDateString();
    }

    public function for(string $role): ?array
    {
        $board = new BoardHome($this->userId, $this->site, $this->today);
        $data = match ($role) {
            'area_lead' => ['people' => $this->people(), 'talk' => $this->talk(), 'week' => $this->week()],
            'sst_supervisor' => ['route' => $this->route(), 'blocked' => $this->blocked(), 'reports' => $this->reports()],
            'occupational_doctor' => ['appointments' => $this->appointments(), 'conclusions' => $this->conclusions(), 'returns' => $this->returns(), 'due' => $this->due()],
            'health_staff' => ['schedule' => $this->due(), 'certificates' => $this->certificates(), 'appointments' => $this->appointments(), 'clinic' => $this->clinic()],
            'hr' => ['starters' => $this->starters(), 'absent' => $this->absent(), 'risst' => $this->risst(), 'sctr' => $this->sctr()],
            'committee_member' => ['meeting' => $board->meeting(), 'agreements' => $board->agreements()],
            'management' => ['status' => $board->status(), 'attention' => $board->attention()],
            // El administrador de la cuenta tiene todo lo del Jefe de SST.
            'sst_manager', 'account_admin' => ['due' => $this->due(), 'report' => $board->report(), 'areas' => $board->areas(), 'asked' => $board->asked(), 'norms' => $board->norms()],
            'external_auditor' => AuditorWorkspace::home($this->userId),
            default => null,
        };

        return $data === null ? null : ['code' => $role, 'today' => $this->today] + $data;
    }

    private function can(string $permission): bool
    {
        return in_array($permission, Permissions::effective(), true);
    }

    /** Recorte de los trabajadores: alcance de la membresía y, si se eligió, la sede del filtro. */
    private function workers(string $alias = 'w'): string
    {
        return Scope::andTable('workers', $alias).$this->siteSql("{$alias}.current_site_id");
    }

    /** Recorte de una tabla con sede y área propias. */
    private function placed(string $alias): string
    {
        return Scope::andSql("{$alias}.site_id", "{$alias}.area_id").$this->siteSql("{$alias}.site_id");
    }

    /** La sede ya llega validada como uuid por el controlador. */
    private function siteSql(string $column): string
    {
        return $this->site ? " and {$column} = '{$this->site}'::uuid" : '';
    }

    private function plusDays(int $days): string
    {
        return date('Y-m-d', strtotime("{$this->today} +{$days} days"));
    }

    // ── Quién puede trabajar (M-FOT) ─────────────────────────────────────────

    private const CREDENTIAL = "left join lateral (select x.id, x.credential_type_id, x.expires_on, x.status from credentials x
            where x.worker_id = w.id and x.deleted_at is null and x.status <> 'revoked' order by x.issued_at desc nulls last, x.created_at desc limit 1) c on true";

    /** @return array{state: string, notes: list<string>} «no», «warn», «ok» o «unknown» (sin fotocheck no se puede comprobar) */
    private function readiness(object $r): array
    {
        if (! $r->credential_id) {
            return ['state' => 'unknown', 'notes' => []];
        }
        $expires = $r->expires_on ? substr((string) $r->expires_on, 0, 10) : null;
        $ev = PeopleRules::credentialEvaluation($r->credential_type_id, $r->id, null, $expires);
        if ($ev['reasons']) {
            return ['state' => 'no', 'notes' => array_column($ev['reasons'], 'text')];
        }

        return $ev['observations'] ? ['state' => 'warn', 'notes' => $ev['observations']] : ['state' => 'ok', 'notes' => []];
    }

    private function people(): ?array
    {
        if (! $this->can('trb.workers.read') || ! $this->can('fot.credentials.read')) {
            return null;
        }
        $from = "from workers w left join positions p on p.id = w.current_position_id
                 left join lateral (select max(a.ends_on) as until from absences a where a.worker_id = w.id and a.deleted_at is null and a.status <> 'cancelled'
                                       and a.starts_on <= '{$this->today}' and a.ends_on >= '{$this->today}') ab on true ".self::CREDENTIAL."
                where w.deleted_at is null and w.status in ('active', 'on_leave') and (w.hire_on is null or w.hire_on <= '{$this->today}')".$this->workers();
        $total = (int) DB::selectOne("select count(*) as n {$from}")->n;
        $rows = DB::select("select w.id, w.full_name, w.status, p.name as position, ab.until, c.id as credential_id, c.credential_type_id, c.expires_on {$from}
                             order by (c.status in ('not_enabled', 'expired')) desc nulls last, w.full_name limit ".self::LIVE_PEOPLE);
        $away = $this->can('des.absences.read');
        $items = array_map(function ($r) use ($away) {
            // El descanso solo dice que hoy no está y hasta cuándo, nunca el motivo.
            $r2 = $r->until || $r->status === 'on_leave' ? ['state' => 'away', 'notes' => []] : $this->readiness($r);

            return ['id' => $r->id, 'name' => $r->full_name, 'position' => $r->position, 'credential_id' => $r->credential_id,
                'until' => $away ? $r->until : null] + $r2;
        }, $rows);
        $rank = ['no' => 0, 'warn' => 1, 'unknown' => 2, 'away' => 3, 'ok' => 4];
        usort($items, fn ($a, $b) => [$rank[$a['state']], $a['name']] <=> [$rank[$b['state']], $b['name']]);

        return ['total' => $total, 'checked' => count($items), 'counts' => array_count_values(array_column($items, 'state')), 'items' => $items];
    }

    private function blocked(): ?array
    {
        if (! $this->can('fot.credentials.read') || ! $this->can('trb.workers.read')) {
            return null;
        }
        $where = 'from workers w '.self::CREDENTIAL." where w.deleted_at is null and w.status = 'active' and c.status in ('not_enabled', 'expired')".$this->workers();
        $rows = DB::select("select w.id, w.full_name, c.id as credential_id, c.credential_type_id, c.expires_on {$where} order by w.full_name limit ".self::LIVE_PEOPLE);
        $items = [];
        $cleared = 0;
        foreach ($rows as $r) {
            $x = $this->readiness($r);
            if ($x['state'] === 'no') {
                $items[] = ['id' => $r->id, 'name' => $r->full_name, 'credential_id' => $r->credential_id, 'note' => $x['notes'][0], 'more' => count($x['notes']) - 1];
            } else {
                $cleared++;
            }
        }

        return ['total' => (int) DB::selectOne("select count(*) as n {$where}")->n - $cleared, 'items' => array_slice($items, 0, 5)];
    }

    // ── Jefe de área ─────────────────────────────────────────────────────────

    private function talk(): ?array
    {
        if (! $this->can('ch5.safety_talks.read')) {
            return null;
        }
        $t = DB::selectOne("select t.id, t.topic, t.status from safety_talks t where t.deleted_at is null and t.status <> 'cancelled' and t.talk_on = ?".$this->placed('t')."
                             order by (t.status = 'closed') desc, t.created_at desc limit 1", [$this->today]);

        return ['id' => $t?->id, 'topic' => $t?->topic, 'done' => $t?->status === 'closed', 'can_create' => $this->can('ch5.safety_talks.create')];
    }

    /** Lo que la persona tiene a su nombre en los próximos 7 días. */
    private function week(): array
    {
        $out = [];
        if ($this->can('ins.inspections.read')) {
            foreach (DB::select("select i.id, i.title, i.scheduled_on as due from inspections i where i.deleted_at is null and i.status in ('scheduled', 'in_progress')
                                  and i.scheduled_on between ? and ? and (i.inspector_user_id = ? or i.inspector_worker_id in (select id from workers where user_id = ? and deleted_at is null))
                                  order by i.scheduled_on limit 5", [$this->today, $this->plusDays(7), $this->userId, $this->userId]) as $r) {
                $out[] = ['module' => 'INS', 'table' => 'inspections', 'id' => $r->id, 'title' => $r->title, 'due' => $r->due];
            }
        }
        if ($this->can('acr.corrective_actions.read')) {
            foreach (DB::select("select a.id, a.title, a.due_on as due from corrective_actions a where a.deleted_at is null and a.status in ('open', 'in_progress')
                                  and a.due_on between ? and ? and (a.responsible_user_id = ? or a.responsible_worker_id in (select id from workers where user_id = ? and deleted_at is null))
                                  order by a.due_on limit 5", [$this->today, $this->plusDays(7), $this->userId, $this->userId]) as $r) {
                $out[] = ['module' => 'ACR', 'table' => 'corrective_actions', 'id' => $r->id, 'title' => $r->title, 'due' => $r->due];
            }
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['due'], (string) $b['due']));

        return array_slice($out, 0, 6);
    }

    // ── Supervisor de SST ────────────────────────────────────────────────────

    /** Permisos, inspecciones y correcciones por confirmar, en el orden del día: primero lo que tiene hora. */
    private function route(): array
    {
        $out = [];
        if ($this->can('ptr.work_permits.read')) {
            foreach (DB::select("select p.id, p.status, p.work_description, t.name as type, coalesce(ar.name, s.name) as place, p.location_text, w.full_name as leader,
                                        case when jsonb_typeof(p.crew) = 'array' then jsonb_array_length(p.crew) else 0 end as crew,
                                        case when (p.valid_from at time zone 'America/Lima')::date = ?::date then to_char(p.valid_from at time zone 'America/Lima', 'HH24:MI') end as at
                                   from work_permits p join permit_types t on t.id = p.permit_type_id left join areas ar on ar.id = p.area_id left join sites s on s.id = p.site_id
                                   left join workers w on w.id = p.executor_leader_worker_id
                                  where p.deleted_at is null and p.status in ('pending_approval', 'active')
                                    and (p.valid_from at time zone 'America/Lima')::date <= ?::date and (p.valid_until at time zone 'America/Lima')::date >= ?::date".$this->placed('p')."
                                  order by (p.status = 'pending_approval') desc, p.valid_from limit 8", [$this->today, $this->today, $this->today]) as $r) {
                $out[] = ['kind' => $r->status === 'pending_approval' ? 'permit_pending' : 'permit_active', 'module' => 'PTR', 'table' => 'work_permits', 'id' => $r->id,
                    'at' => $r->at, 'title' => $r->type, 'place' => $r->location_text ?: $r->place, 'text' => $r->work_description, 'person' => $r->leader, 'crew' => (int) $r->crew];
            }
        }
        if ($this->can('ins.inspections.read')) {
            foreach (DB::select("select i.id, i.title, coalesce(ar.name, s.name) as place from inspections i left join areas ar on ar.id = i.area_id left join sites s on s.id = i.site_id
                                  where i.deleted_at is null and i.status in ('scheduled', 'in_progress') and i.scheduled_on = ?
                                    and (i.inspector_user_id = ? or (i.inspector_user_id is null and i.inspector_worker_id is null)
                                         or i.inspector_worker_id in (select id from workers where user_id = ? and deleted_at is null))".$this->placed('i').'
                                  order by i.title limit 8', [$this->today, $this->userId, $this->userId]) as $r) {
                $out[] = ['kind' => 'inspection', 'module' => 'INS', 'table' => 'inspections', 'id' => $r->id, 'at' => null, 'title' => $r->title, 'place' => $r->place, 'text' => null, 'person' => null, 'crew' => 0];
            }
        }
        if ($this->can('acr.corrective_actions.verify')) {
            // Quien resolvió la corrección no la confirma: la ve otra persona.
            foreach (DB::select("select a.id, a.title, coalesce(ar.name, s.name) as place, coalesce(u.full_name, w.full_name) as person
                                   from corrective_actions a left join areas ar on ar.id = a.area_id left join sites s on s.id = a.site_id
                                   left join users u on u.id = a.responsible_user_id left join workers w on w.id = a.responsible_worker_id
                                  where a.deleted_at is null and a.status = 'pending_verification' and a.responsible_user_id is distinct from ?::uuid
                                    and w.user_id is distinct from ?::uuid".$this->placed('a').'
                                  order by a.completed_at nulls last, a.due_on limit 5', [$this->userId, $this->userId]) as $r) {
                $out[] = ['kind' => 'verify', 'module' => 'ACR', 'table' => 'corrective_actions', 'id' => $r->id, 'at' => null, 'title' => $r->title, 'place' => $r->place, 'text' => null, 'person' => $r->person, 'crew' => 0];
            }
        }
        $rank = ['permit_pending' => 0, 'permit_active' => 1, 'inspection' => 2, 'verify' => 3];
        usort($out, fn ($a, $b) => [$a['at'] ?? '99', $rank[$a['kind']]] <=> [$b['at'] ?? '99', $rank[$b['kind']]]);

        return $out;
    }

    private function reports(): ?array
    {
        if (! $this->can('act.substandard_reports.read')) {
            return null;
        }
        $r = DB::selectOne("select count(*) filter (where (r.reported_at at time zone 'America/Lima')::date >= ?::date) as recent,
                                   count(*) filter (where r.status in ('received', 'triaged') and r.assigned_to_user_id is null and r.corrective_action_id is null) as unassigned
                              from substandard_reports r where r.deleted_at is null and r.status <> 'rejected'".$this->placed('r'), [$this->plusDays(-1)]);

        return ['recent' => (int) $r->recent, 'unassigned' => (int) $r->unassigned];
    }

    // ── Salud ocupacional: solo la orden y la aptitud de la base principal, nunca la base médica ────────────────

    private function appointments(): ?array
    {
        if (! $this->can('emo.medical_exam_orders.read')) {
            return null;
        }

        return array_map(fn ($r) => ['id' => $r->id, 'name' => $r->full_name, 'at' => $r->at, 'exam' => self::EXAMS[$r->exam_type] ?? self::EXAMS['other'], 'attended' => $r->status !== 'scheduled'],
            DB::select("select o.id, o.exam_type, o.status, w.full_name, to_char(o.scheduled_at at time zone 'America/Lima', 'HH24:MI') as at
                          from medical_exam_orders o join workers w on w.id = o.worker_id
                         where o.deleted_at is null and o.status in ('scheduled', 'attended', 'result_registered', 'closed')
                           and (o.scheduled_at at time zone 'America/Lima')::date = ?::date".$this->workers().' order by o.scheduled_at, w.full_name limit 40', [$this->today]));
    }

    /** Resultados registrados que esperan que el médico emita la aptitud. */
    private function conclusions(): ?array
    {
        return $this->orders("o.status = 'result_registered' and not exists (select 1 from fitness_status f where f.medical_exam_order_id = o.id and f.deleted_at is null)");
    }

    /** Exámenes atendidos cuyo resultado todavía no se registra. */
    private function clinic(): ?array
    {
        return $this->orders("o.status = 'attended'");
    }

    private function orders(string $where): ?array
    {
        if (! $this->can('emo.medical_exam_orders.read')) {
            return null;
        }
        $sql = "from medical_exam_orders o join workers w on w.id = o.worker_id where o.deleted_at is null and {$where}".$this->workers();

        return ['total' => (int) DB::selectOne("select count(*) as n {$sql}")->n,
            'items' => array_map(fn ($r) => ['id' => $r->id, 'name' => $r->full_name, 'exam' => self::EXAMS[$r->exam_type] ?? self::EXAMS['other'], 'clinic' => $r->clinic_name, 'days' => $r->days === null ? null : (int) $r->days],
                DB::select("select o.id, o.exam_type, o.clinic_name, w.full_name, ?::date - (o.attended_at at time zone 'America/Lima')::date as days {$sql} order by o.attended_at nulls last, w.full_name limit 5", [$this->today]))];
    }

    /** Trabajadores sin aptitud vigente, o que vence pronto, y que todavía no tienen cita. */
    private function due(): ?array
    {
        if (! $this->can('emo.medical_exam_orders.read')) {
            return null;
        }
        $days = (int) LegalParams::number('emo_due_notice_days', 30);
        $sql = "from workers w left join sites s on s.id = w.current_site_id left join positions p on p.id = w.current_position_id
                left join fitness_status f on f.worker_id = w.id and f.is_current and f.deleted_at is null
               where w.deleted_at is null and w.status = 'active' and (f.id is null or f.valid_until <= '{$this->plusDays($days)}')
                 and not exists (select 1 from medical_exam_orders o where o.worker_id = w.id and o.deleted_at is null
                                   and (o.status in ('attended', 'result_registered') or (o.status = 'scheduled' and (o.scheduled_at at time zone 'America/Lima')::date >= '{$this->today}')))".$this->workers();

        return ['days' => $days, 'total' => (int) DB::selectOne("select count(*) as n {$sql}")->n, 'can_create' => $this->can('emo.medical_exam_orders.create'),
            'items' => DB::select("select w.id, w.full_name as name, p.name as position, s.name as site, f.valid_until as until {$sql} order by f.valid_until nulls last, w.full_name limit 6")];
    }

    /** Quienes terminan su descanso en los próximos 14 días y no tienen otro que lo continúe. */
    private function returns(): ?array
    {
        if (! $this->can('des.absences.read')) {
            return null;
        }

        return DB::select("select a.id, w.full_name as name, a.ends_on + 1 as back_on from absences a join workers w on w.id = a.worker_id and w.deleted_at is null
                            where a.deleted_at is null and a.status <> 'cancelled' and a.absence_type in ('medical_leave', 'occupational_accident', 'occupational_disease', 'maternity')
                              and a.starts_on <= ?::date and a.ends_on between ?::date and ?::date
                              and not exists (select 1 from absences n where n.worker_id = a.worker_id and n.id <> a.id and n.deleted_at is null and n.status <> 'cancelled'
                                                and n.starts_on <= a.ends_on + 1 and n.ends_on > a.ends_on)".$this->workers().'
                            order by a.ends_on, w.full_name limit 8', [$this->today, $this->today, $this->plusDays(14)]);
    }

    /** Descansos con el certificado sin recibir o recibido y sin registrar. */
    private function certificates(): ?array
    {
        if (! $this->can('des.absences.read')) {
            return null;
        }
        $sql = "from absences a join workers w on w.id = a.worker_id and w.deleted_at is null
               where a.deleted_at is null and a.status not in ('cancelled', 'closed') and a.absence_type in ('medical_leave', 'occupational_accident', 'occupational_disease', 'maternity')
                 and a.medical_leave_ref is null and a.starts_on >= '{$this->plusDays(-60)}'".$this->workers();

        return ['total' => (int) DB::selectOne("select count(*) as n {$sql}")->n,
            'items' => DB::select("select a.id, w.full_name as name, a.starts_on, a.ends_on, a.certificate_received as received {$sql} order by a.certificate_received desc, a.starts_on limit 5")];
    }

    // ── Recursos Humanos ─────────────────────────────────────────────────────

    /** Quienes ingresan desde hoy hasta en 14 días, con lo que les falta para poder ingresar. */
    private function starters(): ?array
    {
        if (! $this->can('trb.workers.read')) {
            return null;
        }
        $fot = $this->can('fot.credentials.read');
        $emo = $this->can('emo.medical_exam_orders.read');
        $rows = DB::select("select w.id, w.full_name, w.hire_on, p.name as position, c.id as credential_id, c.credential_type_id, c.expires_on,
                                   exists (select 1 from fitness_status f where f.worker_id = w.id and f.is_current and f.deleted_at is null and f.status in ('fit', 'fit_with_restrictions')
                                             and (f.valid_until is null or f.valid_until >= w.hire_on)) as fit
                              from workers w left join positions p on p.id = w.current_position_id ".self::CREDENTIAL."
                             where w.deleted_at is null and w.status = 'active' and w.hire_on between ? and ?".$this->workers().' order by w.hire_on, w.full_name limit 10', [$this->today, $this->plusDays(14)]);

        return array_map(function ($r) use ($fot, $emo) {
            $missing = $fot && $r->credential_id ? $this->readiness($r)['notes'] : [];
            if ($emo && ! $r->fit && ! in_array(PeopleRules::EMO_PENDING, $missing, true)) {
                array_unshift($missing, PeopleRules::EMO_PENDING);
            }
            if ($fot && ! $r->credential_id) {
                $missing[] = 'Emitir su fotocheck';
            }

            return ['id' => $r->id, 'name' => $r->full_name, 'position' => $r->position, 'hire_on' => $r->hire_on, 'missing' => $missing];
        }, $rows);
    }

    /** Quién no está hoy y cuándo vuelve. El motivo no se envía. */
    private function absent(): ?array
    {
        if (! $this->can('des.absences.read')) {
            return null;
        }
        $sql = "from absences a join workers w on w.id = a.worker_id and w.deleted_at is null
               where a.deleted_at is null and a.status <> 'cancelled' and a.starts_on <= '{$this->today}' and a.ends_on >= '{$this->today}'".$this->workers();

        return ['total' => (int) DB::selectOne("select count(distinct w.id) as n {$sql}")->n,
            'items' => DB::select("select w.id, w.full_name as name, max(a.ends_on) + 1 as back_on {$sql} group by w.id, w.full_name order by 3, 2 limit 6")];
    }

    private function risst(): ?array
    {
        if (! $this->can('ris.risst_deliveries.read')) {
            return null;
        }
        $v = DB::selectOne("select id from risst_versions where status = 'effective' and deleted_at is null limit 1");
        if (! $v) {
            return null;
        }
        $n = DB::selectOne("select count(*) as n, count(*) filter (where w.hire_on >= date_trunc('month', ?::date)) as recent from workers w
                             where w.deleted_at is null and w.status = 'active' and (w.hire_on is null or w.hire_on <= ?::date)
                               and not exists (select 1 from risst_deliveries d where d.worker_id = w.id and d.risst_version_id = ? and d.status = 'delivered' and d.deleted_at is null)".$this->workers(),
            [$this->today, $this->today, $v->id]);

        return ['pending' => (int) $n->n, 'recent' => (int) $n->recent, 'can_deliver' => $this->can('ris.risst_deliveries.create')];
    }

    /** La póliza propia que vence primero (salud o pensión) y a cuántos trabajadores cubre. */
    private function sctr(): ?array
    {
        if (! $this->can('sct.sctr_policies.read')) {
            return null;
        }
        $p = DB::selectOne("select p.id, p.coverage_kind, p.ends_on,
                                   (select count(distinct c.worker_id) from sctr_coverages c where c.sctr_policy_id = p.id and c.deleted_at is null and c.status = 'covered' and c.worker_id is not null) as people
                              from sctr_policies p where p.deleted_at is null and p.contractor_id is null and p.status in ('active', 'expiring') and p.ends_on >= ? order by p.ends_on limit 1", [$this->today]);

        return ['policy' => $p ? ['id' => $p->id, 'kind' => $p->coverage_kind === 'pension' ? 'pensión' : 'salud', 'ends_on' => $p->ends_on, 'people' => (int) $p->people] : null];
    }
}
