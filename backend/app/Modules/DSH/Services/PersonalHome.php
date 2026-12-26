<?php

namespace App\Modules\DSH\Services;

use App\Core\Auth\Permissions;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Modules\AUL\AulController;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\AUL\Forum\ForumAlerts;
use App\Modules\AUL\TrainerAccess;
use App\Modules\CTR\ContractorStatus;
use App\Modules\REC\AuditorWorkspace;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Support\Facades\DB;

/**
 * Inicio de quienes no ven el tablero de la empresa (GET /dsh/home/mine): contratista, capacitador, participante externo y
 * el auditor externo al que solo se le dieron algunos módulos.
 * Cada uno recibe solo lo suyo: su empresa contratista, sus cursos asignados o sus matrículas.
 */
final class PersonalHome
{
    public const ROLES = ['contractor_admin', 'trainer', 'external_learner', 'external_auditor'];

    private const LIVE_PEOPLE = 60;

    private string $today;

    public function __construct(private string $userId)
    {
        $this->today = DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
    }

    public function for(string $role): ?array
    {
        $data = match ($role) {
            'contractor_admin' => $this->contractor(),
            'trainer' => ['grading' => $this->grading(), 'questions' => $this->questions(), 'classes' => $this->classes(), 'lagging' => $this->lagging()],
            'external_learner' => ['courses' => $this->courses(), 'certificates' => $this->certificates()],
            'external_auditor' => AuditorWorkspace::home($this->userId),
            default => null,
        };

        return $data === null ? null : ['code' => $role, 'today' => $this->today] + $data;
    }

    private function can(string $permission): bool
    {
        return in_array($permission, Permissions::effective(), true);
    }

    private function plusDays(int $days, ?string $from = null): string
    {
        return date('Y-m-d', strtotime(($from ? substr($from, 0, 10) : $this->today)." +{$days} days"));
    }

    // ── Contratista ──────────────────────────────────────────────────────────

    private function contractor(): ?array
    {
        $id = ContractorStatus::scopedContractorId();
        $c = $id ? DB::selectOne('select id, legal_name, trade_name, risk_level, status from contractors where id = ? and deleted_at is null', [$id]) : null;
        if (! $c || ! $this->can('ctr.contractors.read')) {
            return null;
        }

        return [
            'name' => $c->trade_name ?: $c->legal_name,
            'principal' => DB::selectOne('select coalesce(trade_name, legal_name) as name from companies where id = ?', [app(CompanyContext::class)->companyId])?->name,
            'tomorrow' => $this->plusDays(1),
            'people' => $this->crew($c),
            'papers' => $this->papers($c),
            'insurance' => $this->insurance($c),
            'contact' => $this->contact(),
        ];
    }

    /** Quién puede entrar mañana: las mismas condiciones que revisa la garita (AddonRules::access), a la fecha de mañana. */
    private function crew(object $c): ?array
    {
        if (! $this->can('ctr.contractor_workers.read') || ! $this->can('fot.credentials.read')) {
            return null;
        }
        $day = $this->plusDays(1);
        $total = (int) DB::selectOne("select count(*) as n from contractor_workers where contractor_id = ? and deleted_at is null and status <> 'inactive'", [$c->id])->n;
        $rows = DB::select(
            "select w.id, trim(w.first_name || ' ' || w.paternal_last_name) as name, w.position_text, w.status, w.access_enabled, x.id as credential_id, x.credential_type_id, x.expires_on,
                    exists (select 1 from contractor_accreditations a where a.contractor_id = w.contractor_id and a.deleted_at is null and a.status in ('accredited', 'expiring')
                              and (a.expires_on is null or a.expires_on >= ?::date) and (a.starts_on is null or a.starts_on <= ?::date) and (a.ends_on is null or a.ends_on >= ?::date)
                              and (a.contractor_worker_ids = '{}' or w.id = any(a.contractor_worker_ids))) as accredited
               from contractor_workers w
               left join lateral (select k.id, k.credential_type_id, k.expires_on from credentials k where k.contractor_worker_id = w.id and k.deleted_at is null and k.status <> 'revoked'
                                   order by k.issued_at desc nulls last limit 1) x on true
              where w.contractor_id = ? and w.deleted_at is null and w.status <> 'inactive' order by w.paternal_last_name, w.first_name limit ".self::LIVE_PEOPLE, [$day, $day, $day, $c->id]);
        $items = array_map(function ($w) use ($c, $day) {
            $notes = [];
            if ($w->status !== 'active' || ! $w->access_enabled) {
                $notes[] = 'Tiene el acceso bloqueado';
            }
            if ($c->status !== 'active') {
                $notes[] = in_array($c->status, ['suspended', 'blocked', 'inactive'], true) ? 'Tu empresa está suspendida' : 'Tu empresa todavía no está habilitada';
            } elseif (! $w->accredited) {
                $notes[] = 'Falta la acreditación de tu empresa';
            }
            if (! $w->credential_id) {
                $notes[] = 'Todavía no tiene fotocheck';
            } else {
                $expires = $w->expires_on ? substr((string) $w->expires_on, 0, 10) : null;
                foreach (PeopleRules::credentialEvaluation($w->credential_type_id, null, $w->id, $expires, $day)['reasons'] as $r) {
                    // La acreditación de la empresa ya se dijo arriba.
                    if ($r['type'] !== 'accreditation' || $w->accredited) {
                        $notes[] = $r['text'];
                    }
                }
            }

            return ['id' => $w->id, 'name' => $w->name, 'position' => $w->position_text, 'ok' => $notes === [], 'notes' => $notes];
        }, $rows);
        usort($items, fn ($a, $b) => $a['ok'] <=> $b['ok']);

        return ['total' => $total, 'checked' => count($items), 'ready' => count(array_filter($items, fn ($i) => $i['ok'])), 'items' => $items];
    }

    /** Documentos obligatorios de la empresa contratista que faltan, fueron observados o vencen pronto. */
    private function papers(object $c): ?array
    {
        if (! $this->can('ctr.contractor_documents.read')) {
            return null;
        }
        $rank = ['expired' => 0, 'rejected' => 1, 'observed' => 1, 'pending' => 2, 'expiring' => 3];
        $rows = array_values(array_filter(ContractorStatus::checklist(ContractorStatus::requirements($c, 'company'), ContractorStatus::latestDocuments($c->id)),
            fn ($i) => $i['is_mandatory'] && isset($rank[$i['state']])));
        usort($rows, fn ($a, $b) => [$rank[$a['state']], $a['name']] <=> [$rank[$b['state']], $b['name']]);

        return array_map(fn ($i) => ['id' => $i['id'], 'name' => $i['name'], 'state' => $i['state'],
            'expires_on' => $i['document']['expires_on'] ?? null, 'comment' => in_array($i['state'], ['observed', 'rejected'], true) ? $i['document']['review_comments'] : null], $rows);
    }

    /** El seguro (salud y pensión) que falta o vence primero. */
    private function insurance(object $c): ?array
    {
        if (! $this->can('sct.sctr_policies.read')) {
            return null;
        }
        $ends = array_column(DB::select("select coverage_kind, max(ends_on) as until from sctr_policies where contractor_id = ? and deleted_at is null and status <> 'cancelled' and starts_on <= ? group by 1",
            [$c->id, $this->plusDays(1)]), 'until', 'coverage_kind');
        $out = [];
        foreach (['health' => 'salud', 'pension' => 'pensión'] as $kind => $label) {
            $until = isset($ends[$kind]) ? substr((string) $ends[$kind], 0, 10) : null;
            $state = $until === null ? 'missing' : ($until < $this->today ? 'expired' : ($until <= $this->plusDays(ContractorStatus::SOON_DAYS) ? 'expiring' : 'ok'));
            if ($state !== 'ok') {
                $out[] = ['kind' => $label, 'state' => $state, 'until' => $until];
            }
        }
        $blocks = (bool) DB::selectOne("select 1 as ok from credential_requirements where requirement_type = 'sctr' and is_blocking and deleted_at is null limit 1");

        return ['items' => $out, 'blocks_entry' => $blocks];
    }

    /** Quien invitó al contratista, si sigue trabajando en la empresa principal. */
    private function contact(): ?array
    {
        $u = DB::selectOne(
            "select u.full_name, u.email, r.name as role from memberships me join memberships m on m.user_id = me.invited_by and m.company_id = me.company_id and m.deleted_at is null and m.status = 'active'
               join users u on u.id = m.user_id join roles r on r.id = m.role_id where me.id = ? limit 1", [app(CompanyContext::class)->membershipId]);

        return $u ? ['name' => $u->full_name, 'role' => $u->role, 'email' => $u->email] : null;
    }

    /**
     * GET /dsh/home/codes — el enlace del QR de cada persona del contratista que hoy tiene fotocheck, para que se lo envíe.
     * Es el mismo QR del fotocheck impreso.
     */
    public function codes(): array
    {
        $id = ContractorStatus::requirePortalContractor()->id;
        $rows = DB::select(
            "select distinct on (w.id) w.id, trim(w.first_name || ' ' || w.paternal_last_name) as name, k.company_id, k.credential_number, k.token_rotation, encode(k.token_hash, 'hex') as hash
               from contractor_workers w join credentials k on k.contractor_worker_id = w.id and k.deleted_at is null and k.status <> 'revoked'
              where w.contractor_id = ? and w.deleted_at is null and w.status = 'active' order by w.id, k.issued_at desc nulls last", [$id]);
        $out = [];
        foreach ($rows as $r) {
            $token = PeopleRules::credentialToken($r->company_id, $r->credential_number, (int) $r->token_rotation);
            // Un código que ya no coincide con el guardado no abriría la puerta: no se envía.
            if (hash_equals($r->hash, hash('sha256', $token))) {
                $out[] = ['id' => $r->id, 'name' => $r->name, 'url' => rtrim((string) config('escudo.frontend_url'), '/').'/verificar/fotocheck/'.$token];
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $out;
    }

    // ── Capacitador ──────────────────────────────────────────────────────────

    private const MINE = 'exists (select 1 from trainer_permissions tp where tp.course_id = c.id and tp.trainer_user_id = ? and tp.deleted_at is null)';

    /** Evaluaciones entregadas que esperan su nota, por curso. */
    private function grading(): ?array
    {
        if (! $this->can('aul.quiz_attempts.update')) {
            return null;
        }
        $rows = DB::select(
            "select c.id, c.title, count(*) as n, min(q.submitted_at) as since from quiz_attempts q join course_enrollments e on e.id = q.enrollment_id and e.deleted_at is null join courses c on c.id = e.course_id
              where q.deleted_at is null and q.status = 'submitted' and ".self::MINE.' group by c.id, c.title order by 4', [$this->userId]);

        return array_values(array_map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'count' => (int) $r->n],
            array_filter($rows, fn ($r) => TrainerAccess::can($r->id, 'can_grade'))));
    }

    /** Consultas de los foros de sus cursos que nadie respondió, de la más antigua a la más nueva. */
    private function questions(): ?array
    {
        if (! $this->can('aul.course_forums.update')) {
            return null;
        }
        [$staff, $bind] = ForumAccess::staffCourses('c.id');
        $sla = max(1, (int) LegalParams::number('aul.forum_answer_sla_hours', 48));
        $sql = ForumAlerts::UNANSWERED.$staff;

        return ['total' => (int) DB::selectOne("select count(*) as n {$sql}", $bind)->n,
            'items' => array_map(fn ($r) => ['id' => $r->id, 'forum_id' => $r->forum_id, 'title' => $r->title, 'course' => $r->course, 'late' => (bool) $r->late],
                DB::select("select t.id, t.title, f.id as forum_id, c.title as course, t.created_at + make_interval(hours => coalesce(f.answer_sla_hours, ?)) <= now() as late {$sql} order by t.created_at limit 4", [$sla, ...$bind]))];
    }

    /** Sus próximas sesiones, con cuántas personas están en la lista. */
    private function classes(): ?array
    {
        if (! $this->can('cap.training_sessions.read')) {
            return null;
        }

        return array_map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'on' => $r->on, 'at' => $r->at, 'place' => $r->place, 'people' => (int) $r->people],
            DB::select("select s.id, t.title, (s.starts_at at time zone 'America/Lima')::date as on, to_char(s.starts_at at time zone 'America/Lima', 'HH24:MI') as at, coalesce(nullif(s.location, ''), si.name) as place,
                               (select count(*) from training_attendances a where a.session_id = s.id and a.deleted_at is null) as people
                          from training_sessions s join trainings t on t.id = s.training_id left join sites si on si.id = s.site_id
                         where s.deleted_at is null and s.status = 'scheduled' and s.instructor_user_id = ? and (s.starts_at at time zone 'America/Lima')::date >= ?::date
                         order by s.starts_at limit 5", [$this->userId, $this->today]));
    }

    /** Participantes de sus cursos sin actividad (mismo plazo que «Mis cursos» del aula). */
    private function lagging(): ?array
    {
        if (! $this->can('aul.course_enrollments.read')) {
            return null;
        }
        $days = max(1, (int) LegalParams::number('aul_inactive_learner_days', 7));
        $rows = DB::select(
            "select c.id, c.title, coalesce(w.full_name, xl.first_name || ' ' || xl.last_name, cw.first_name || ' ' || cw.paternal_last_name, 'Participante') as name
               from course_enrollments e join courses c on c.id = e.course_id and c.deleted_at is null and c.status in ('published', 'closed')
               left join workers w on w.id = e.worker_id left join external_learners xl on xl.id = e.external_learner_id left join contractor_workers cw on cw.id = e.contractor_worker_id
              where e.deleted_at is null and e.status in ('enrolled', 'in_progress') and (e.access_until is null or e.access_until > now())
                and coalesce(e.last_activity_at, e.enrolled_at) < now() - make_interval(days => ?::int) and ".self::MINE.' order by c.title, coalesce(e.last_activity_at, e.enrolled_at)', [$days, $this->userId]);
        $by = [];
        foreach ($rows as $r) {
            $by[$r->id] ??= ['id' => $r->id, 'title' => $r->title, 'names' => [], 'total' => 0, 'can_message' => TrainerAccess::can($r->id, 'can_message_participants')];
            $by[$r->id]['total']++;
            if (count($by[$r->id]['names']) < 3) {
                $by[$r->id]['names'][] = $r->name;
            }
        }

        return ['days' => $days, 'courses' => array_slice(array_values($by), 0, 4)];
    }

    // ── Participante externo ─────────────────────────────────────────────────

    /** Sus cursos en marcha, con la lección exacta donde sigue y lo que le falta. */
    private function courses(): ?array
    {
        if (! $this->can('aul.courses.read')) {
            return null;
        }
        $rows = DB::select("select e.* from course_enrollments e where e.user_id = ? and e.deleted_at is null and e.status in ('enrolled', 'in_progress') and (e.access_until is null or e.access_until > now())
                             order by e.last_activity_at desc nulls last, e.enrolled_at desc limit 5", [$this->userId]);

        return array_map(function ($e) {
            $p = AulController::player($e->course_id, $e);
            $order = array_flip(array_map(fn ($s) => $s->id, $p['sections']));
            $lessons = $p['lessons'];
            usort($lessons, fn ($a, $b) => ($order[$a->section_id] ?? -1) <=> ($order[$b->section_id] ?? -1));
            $required = array_values(array_filter($lessons, fn ($l) => $l->is_required));
            $left = array_values(array_filter($required, fn ($l) => ! $l->done));
            // La evaluación que ya entregó espera la nota: no es donde sigue.
            $open = array_values(array_filter($left, fn ($l) => empty($l->locked) && empty($l->pending_review)));
            $next = $open[0] ?? null;
            $exam = array_values(array_filter($left, fn ($l) => $l->lesson_type === 'exam'))[0] ?? null;

            return [
                'id' => $e->id, 'title' => $p['course']->title, 'total' => count($required), 'done' => count($required) - count($left),
                'lessons_left' => count(array_filter($left, fn ($l) => $l->lesson_type !== 'exam')), 'exams_left' => count(array_filter($left, fn ($l) => $l->lesson_type === 'exam')),
                'next' => $next ? ['title' => $next->title, 'number' => array_search($next, $required, true) + 1, 'minutes' => $next->duration_minutes === null ? null : (int) $next->duration_minutes, 'exam' => $next->lesson_type === 'exam'] : null,
                'exam' => $exam ? ['title' => $exam->title, 'attempts_left' => $exam->max_attempts ? max(0, (int) $exam->max_attempts - (int) $exam->attempts_used) : null,
                    'open' => empty($exam->locked), 'reason' => $exam->locked_reason ?? null, 'waiting' => (bool) ($exam->pending_review ?? false)] : null,
                'access_until' => $e->access_until,
            ];
        }, $rows);
    }

    private function certificates(): ?array
    {
        if (! $this->can('cap.training_certificates.read')) {
            return null;
        }

        return DB::select("select tc.id, coalesce(tc.course_title, c.title) as title, tc.issued_on, tc.expires_on, tc.status from course_enrollments e join training_certificates tc on tc.id = e.certificate_id and tc.deleted_at is null
                             join courses c on c.id = e.course_id where e.user_id = ? and e.deleted_at is null and tc.status in ('validated', 'pending_validation') order by tc.issued_on desc nulls last limit 5", [$this->userId]);
    }
}
