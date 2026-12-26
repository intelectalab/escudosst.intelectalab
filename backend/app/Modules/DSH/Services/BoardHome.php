<?php

namespace App\Modules\DSH\Services;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Modules\COM\MeetingInputs;
use App\Modules\PSI\StandingRest;
use Illuminate\Support\Facades\DB;

/** Bloques del inicio de quienes dirigen y vigilan: Comité, Gerencia y Jefe de SST (los usa RoleHome). */
final class BoardHome
{
    public function __construct(private string $userId, private ?string $site, private string $today) {}

    private function can(string $permission): bool
    {
        return in_array($permission, Permissions::effective(), true);
    }

    private function on(string $module): bool
    {
        return (bool) DB::selectOne("select 1 as ok from feature_flags where module_code = ? and mode in ('enabled', 'read_only') and deleted_at is null", [$module]);
    }

    private function placed(string $alias): string
    {
        return Scope::andSql("{$alias}.site_id", "{$alias}.area_id").($this->site ? " and {$alias}.site_id = '{$this->site}'::uuid" : '');
    }

    // ── Comité ───────────────────────────────────────────────────────────────

    /** La próxima reunión de su comité, los temas y lo que cada uno avisó o propuso. */
    public function meeting(): ?array
    {
        if (! $this->can('com.committee_meetings.read')) {
            return null;
        }
        $c = $this->committee();
        $m = $c ? DB::selectOne(
            "select id, number, meeting_type, location, modality, agenda, (scheduled_at at time zone 'America/Lima')::date as on, to_char(scheduled_at at time zone 'America/Lima', 'HH24:MI') as at
               from committee_meetings where committee_id = ? and status = 'scheduled' and deleted_at is null and (scheduled_at at time zone 'America/Lima')::date >= ?::date order by scheduled_at limit 1", [$c->id, $this->today]) : null;
        if (! $m) {
            return ['id' => null, 'committee' => $c?->name];
        }
        $inputs = MeetingInputs::of($m->id, $this->userId);

        return ['id' => $m->id, 'committee' => $c->name, 'type' => $m->meeting_type, 'on' => $m->on, 'at' => $m->at, 'place' => $m->location, 'virtual' => $m->modality === 'virtual',
            'topics' => self::topics($m->agenda), 'proposed' => $inputs['topics'], 'absent' => $inputs['absent'], 'my_absence' => $inputs['mine'],
            'members' => $c ? (int) DB::selectOne("select count(*) as n from committee_members where committee_id = ? and deleted_at is null and status = 'active'", [$c->id])->n : 0,
            'can_reply' => MeetingInputs::canReply($c->id, $this->userId)];
    }

    /** El comité del que es integrante; si no figura en ninguno, el vigente que puede ver. */
    private function committee(): ?object
    {
        return DB::selectOne(
            "select c.id, c.name from committees c where c.deleted_at is null and c.status in ('active', 'installed', 'forming')".Scope::andTable('committees', 'c')."
              order by exists (select 1 from committee_members cm join workers w on w.id = cm.worker_id where cm.committee_id = c.id and cm.deleted_at is null and cm.status = 'active'
                                 and (w.user_id = ? or exists (select 1 from memberships ms where ms.worker_id = w.id and ms.user_id = ? and ms.deleted_at is null))) desc,
                       (c.status = 'active') desc, c.period_start_on desc limit 1", [$this->userId, $this->userId]);
    }

    /** La agenda es un texto libre: cada línea o viñeta es un tema. @return list<string> */
    public static function topics(?string $agenda): array
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('~</(p|li|div|h[1-6])>|<br\s*/?>~i', "\n", (string) $agenda)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn ($l) => trim((string) preg_replace('/^\s*(?:[-*•·–]|\d{1,2}[.)-])\s*/u', '', $l)), preg_split('/\R|;\s+/u', $text) ?: []);

        return array_slice(array_values(array_filter($lines, fn ($l) => mb_strlen($l) > 2)), 0, 10);
    }

    /** Acuerdos: primero los atrasados, luego los que siguen en marcha y los cumplidos en los últimos 90 días. */
    public function agreements(): ?array
    {
        if (! $this->can('com.meeting_agreements.read') || ! ($c = $this->committee())) {
            return null;
        }

        return array_map(fn ($a) => ['id' => $a->id, 'title' => $a->description, 'due' => $a->due_on, 'late' => $a->late === null ? null : (int) $a->late,
            'state' => $a->status === 'fulfilled' ? 'done' : ((int) $a->late > 0 ? 'late' : 'open')],
            DB::select("select a.id, a.description, a.due_on, a.status, ?::date - a.due_on as late from meeting_agreements a join committee_meetings m on m.id = a.meeting_id and m.deleted_at is null
                         where m.committee_id = ? and a.deleted_at is null and (a.status in ('agreed', 'in_progress', 'overdue') or (a.status = 'fulfilled' and a.fulfilled_at >= now() - interval '90 days'))
                         order by (a.status <> 'fulfilled' and a.due_on < ?::date) desc nulls last, (a.status = 'fulfilled'), a.due_on nulls last limit 6", [$this->today, $c->id, $this->today]));
    }

    // ── Gerencia ─────────────────────────────────────────────────────────────

    /** «Cómo estamos»: personas lastimadas en el mes, accidentes del año y personas aptas. */
    public function status(): array
    {
        $injured = $year = null;
        if ($this->can('acc.sst_events.read')) {
            $accident = "e.deleted_at is null and e.status <> 'discarded' and e.event_type in ('fatal_accident', 'disabling_accident', 'minor_accident')".$this->placed('e');
            // Un accidente sin personas registradas todavía cuenta como una.
            $injured = (int) DB::selectOne(
                "select coalesce(sum(greatest(1, (select count(*) from event_people p where p.event_id = e.id and p.deleted_at is null and p.person_role in ('injured', 'affected')))), 0) as n
                   from sst_events e where {$accident} and (e.occurred_at at time zone 'America/Lima')::date between date_trunc('month', ?::date)::date and ?::date", [$this->today, $this->today])->n;
            $y = DB::selectOne("select count(*) as n, count(*) filter (where e.event_type = 'fatal_accident') as fatal, count(*) filter (where e.event_type = 'disabling_accident') as disabling
                                  from sst_events e where {$accident} and (e.occurred_at at time zone 'America/Lima')::date between date_trunc('year', ?::date)::date and ?::date", [$this->today, $this->today]);
            $year = ['total' => (int) $y->n, 'fatal' => (int) $y->fatal, 'disabling' => (int) $y->disabling];
        }
        $fit = null;
        if ($this->on('EMO')) {
            // Solo el número: Gerencia no ve quién ni por qué.
            $f = DB::selectOne("select count(*) as total, count(*) filter (where exists (select 1 from fitness_status f where f.worker_id = w.id and f.is_current and f.deleted_at is null
                                          and f.status in ('fit', 'fit_with_restrictions') and (f.valid_until is null or f.valid_until >= ?::date))) as fit
                                  from workers w where w.deleted_at is null and w.status = 'active'".Scope::andTable('workers', 'w').($this->site ? " and w.current_site_id = '{$this->site}'::uuid" : ''), [$this->today]);
            $fit = ['fit' => (int) $f->fit, 'total' => (int) $f->total];
        }

        return ['injured' => $injured, 'year' => $year, 'fit' => $fit];
    }

    /** El área con más reportes de los últimos 90 días. Con menos de tres reportes no se señala a nadie. Es una cifra, como las del tablero. */
    public function attention(): ?array
    {
        if (! $this->on('ACT')) {
            return null;
        }
        $rows = DB::select(
            "select r.area_id, a.name, count(*) as n, sum(count(*)) over () as total from substandard_reports r left join areas a on a.id = r.area_id
              where r.deleted_at is null and r.status <> 'rejected' and (r.reported_at at time zone 'America/Lima')::date > ?::date - 90".$this->placed('r').' group by r.area_id, a.name order by (r.area_id is null), 3 desc limit 2', [$this->today]);
        $top = $rows[0] ?? null;
        if (! $top || ! $top->area_id || (int) $top->n < 3 || (isset($rows[1]) && $rows[1]->area_id && (int) $rows[1]->n === (int) $top->n)) {
            return null;
        }

        return ['area_id' => $top->area_id, 'area' => $top->name, 'count' => (int) $top->n, 'total' => (int) $top->total];
    }

    // ── Jefe de SST ──────────────────────────────────────────────────────────

    /** El reporte que más tiempo espera respuesta. Un reporte anónimo no lleva nombre. */
    public function report(): ?array
    {
        if (! $this->can('act.substandard_reports.read')) {
            return null;
        }
        $where = "from substandard_reports r left join workers w on w.id = r.reporter_worker_id and not r.is_anonymous left join areas a on a.id = r.area_id where r.deleted_at is null and r.status = 'received'".$this->placed('r');
        $r = DB::selectOne("select r.id, r.description, w.full_name as name, a.name as area, (r.reported_at at time zone 'America/Lima')::date as on, r.photo_file_id is not null as photo {$where} order by r.reported_at limit 1");

        return $r ? ['id' => $r->id, 'text' => $r->description, 'name' => $r->name, 'area' => $r->area, 'on' => $r->on, 'photo' => (bool) $r->photo, 'total' => (int) DB::selectOne("select count(*) as n {$where}")->n] : null;
    }

    /** Normas de 2026: puestos que no cumplen el descanso sentado y cláusula que le falta al reglamento interno. */
    public function norms(): ?array
    {
        $out = StandingRest::gaps($this->can('psi.ergonomic_assessments.read') && $this->on('PSI'), $this->can('ris.risst_versions.read') && $this->on('RIS'));

        return $out ?: null;
    }

    /** Documentos que el auditor externo pidió y nadie respondió. */
    public function asked(): ?array
    {
        if (! $this->can('aui.audits.update') || ! $this->on('AUI')) {
            return null;
        }
        $rows = DB::select("select q.body, u.full_name, (q.created_at at time zone 'America/Lima')::date as on, count(*) over () as total from audit_document_requests q join users u on u.id = q.requested_by
                             where q.status = 'pending' and q.deleted_at is null order by q.created_at limit 1");

        return $rows ? ['text' => $rows[0]->body, 'name' => $rows[0]->full_name, 'on' => $rows[0]->on, 'total' => (int) $rows[0]->total] : null;
    }

    /** «Quién necesita una mano»: correcciones abiertas por área; las atrasadas primero. */
    public function areas(): ?array
    {
        if (! $this->can('acr.corrective_actions.read')) {
            return null;
        }

        return array_map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'open' => (int) $r->open, 'late' => (int) $r->late, 'person' => (int) $r->people === 1 ? $r->person : null],
            DB::select("select ar.id, ar.name, count(*) as open, count(*) filter (where a.due_on < ?::date) as late, count(distinct coalesce(u.full_name, w.full_name)) as people, min(coalesce(u.full_name, w.full_name)) as person
                          from corrective_actions a join areas ar on ar.id = a.area_id left join users u on u.id = a.responsible_user_id left join workers w on w.id = a.responsible_worker_id
                         where a.deleted_at is null and a.status in ('open', 'in_progress', 'overdue')".$this->placed('a').' group by ar.id, ar.name order by 4 desc, 3 desc, 2 limit 5', [$this->today]));
    }
}
