<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trabajo diario del aula (M-AUL):
 *  GET    /aul/admin/courses/{id}/grades.xlsx          libro de calificaciones del curso en Excel (SCR-AUL-06, §11)
 *  GET    /aul/admin/my/availability                   «Mi disponibilidad» del capacitador: sus franjas semanales (SCR-AUL-12)
 *  DELETE /aul/admin/my/availability/{id}              quitar una franja propia
 *  GET    /aul/admin/my/courses                        «Mis cursos» del capacitador: por calificar, rezagados y mensajes (SCR-AUL-13)
 *  GET    /aul/admin/my/courses.xlsx                   lo mismo en Excel: resumen por curso o, con ?course_id, el detalle por participante
 *  GET    /aul/admin/courses/{id}/messages             mensajes enviados a los participantes del curso
 *  POST   /aul/admin/courses/{id}/messages             {body, enrollment_ids?} mensaje a participantes (capacitador con «enviar mensajes»)
 *  POST   /aul/admin/recommendations/preview           a quiénes alcanzaría una recomendación manual: ya aprobados, matriculados o
 *                                                      compradores, ya recomendados y sin consentimiento (SCR-AUL-16)
 *  POST   /aul/admin/recommendations/external          recomendar un curso u oferta a un participante externo o a una empresa compradora
 *  GET    /aul/admin/recommendations/targets           ofertas publicadas y empresas compradoras para elegir
 *  PUT    /aul/admin/recommendations/{id}/message      editar el mensaje de una recomendación por aprobar (SCR-AUL-17)
 *  POST   /aul/admin/recommendations/approve           {ids[]} aprobar en lote (cada una como «Aprobar»)
 */
class AulWorkController extends Controller
{
    public function __construct(private RecordsService $records) {}

    // ───────────── Libro de calificaciones en Excel (SCR-AUL-06) ─────────────

    public function gradesXlsx(string $id): Response
    {
        $c = $this->course($id);
        $g = app(AulAdminController::class)->grades($id)->getData(true)['data'];
        $status = ['enrolled' => 'Sin iniciar', 'in_progress' => 'En curso', 'completed' => 'Aprobado', 'failed' => 'Desaprobado', 'expired' => 'Vencido', 'cancelled' => 'De baja'];
        $scale = $c->scale_name ?: 'Porcentaje (0 a 100)';
        $labels = array_column(DB::select('select id, final_score_label from course_enrollments where course_id = ? and deleted_at is null', [$id]), 'final_score_label', 'id');
        $head = ['Participante', 'Cargo'];
        foreach ($g['exams'] as $e) {
            $head[] = $e['title'].' (mejor %)';
            $head[] = $e['title'].' (intentos)';
        }
        array_push($head, 'Nota final (%)', 'Nota en la escala', 'Aprobado', 'Estado');
        $out = [["Libro de calificaciones · {$c->code} · {$c->title}"], ["Escala: {$scale} · nota mínima: ".($g['passing_score'] ?? 70).' % · peso de cada evaluación según su configuración.'], [], $head];
        foreach ($g['rows'] as $r) {
            $line = [$r['name'], $r['position'] ?? ''];
            foreach ($g['exams'] as $e) {
                $x = $r['exams'][$e['id']] ?? null;
                $line[] = $x['best_pct'] ?? '';
                $line[] = $x ? $x['attempts'] : '';
            }
            array_push($line, $r['final_score'] ?? '', $labels[$r['enrollment_id']] ?? '', $r['passed'] === null ? '' : ($r['passed'] ? 'Sí' : 'No'), $status[$r['status']] ?? $r['status']);
            $out[] = $line;
        }
        if ($g['rows'] === []) {
            $out[] = ['Sin matriculados'];
        }

        return response(Xlsx::build('Calificaciones', $out, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="libro-calificaciones-'.Str::slug($c->code).'.xlsx"',
        ]);
    }

    // ───────────── Mi disponibilidad (SCR-AUL-12) ─────────────

    public function myAvailability(): JsonResponse
    {
        $this->staff();
        $me = (string) auth()->id();

        return response()->json(['data' => [
            'trainer_user_id' => $me,
            'slots' => DB::select(
                "select a.id, a.weekday, to_char(a.start_time, 'HH24:MI') as start_time, to_char(a.end_time, 'HH24:MI') as end_time, a.modality, a.site_id, s.name as site,
                        a.date_from, a.date_to
                   from trainer_availability a left join sites s on s.id = a.site_id
                  where a.trainer_user_id = ? and a.kind = 'weekly' and a.deleted_at is null order by a.weekday, a.start_time", [$me]),
        ]]);
    }

    public function deleteMyAvailability(string $id): JsonResponse
    {
        $this->staff();
        $slot = Str::isUuid($id) ? DB::selectOne('select id from trainer_availability where id = ? and trainer_user_id = ? and deleted_at is null', [$id, (string) auth()->id()]) : null;
        if (! $slot) {
            throw ApiProblem::notFound('La franja no existe o no es tuya.');
        }
        $this->records->delete(Registry::resource('AUL', 'trainer_availability'), $id);

        return response()->json(['data' => ['ok' => true]]);
    }

    // ───────────── Mis cursos del capacitador (SCR-AUL-13) ─────────────

    public function myCourses(): JsonResponse
    {
        return response()->json(['data' => $this->board()]);
    }

    /** GET /aul/admin/my/courses.xlsx: resumen de sus cursos y detalle por participante. */
    public function myCoursesXlsx(): Response
    {
        $b = $this->board();
        $sum = fn (?float $v) => $v ?? '';
        $out = [['Mis cursos'], ["Sin avanzar: sin actividad en {$b['inactive_days']} días. Aprobación al primer intento: evaluaciones calificadas aprobadas en el intento 1. Horas reales: tiempo medido por el aula."], [],
            ['Curso', 'Participante', 'Matriculados', 'Avance (%)', 'Aprobó o completó', 'Aprobación (%)', 'Aprobación al primer intento (%)', 'Horas reales', 'Sin empezar', 'Sin avanzar', 'Por calificar', 'Última actividad']];
        $people = [];
        foreach ($b['courses'] ? DB::select(
            "select e.course_id, e.status, e.progress_pct, e.active_seconds_total, e.started_at, e.last_activity_at, (e.id = any(?::uuid[])) as lagging,
                    coalesce(w.full_name, xl.first_name || ' ' || xl.last_name, cw.first_name || ' ' || cw.paternal_last_name, 'Participante') as name,
                    (select round(100.0 * count(*) filter (where q.passed) / nullif(count(*), 0), 1) from quiz_attempts q where q.enrollment_id = e.id and q.deleted_at is null and q.status = 'graded' and q.attempt_number = 1) as first_pct,
                    (select count(*) from quiz_attempts q where q.enrollment_id = e.id and q.deleted_at is null and q.status = 'submitted') as to_grade
               from course_enrollments e left join workers w on w.id = e.worker_id left join external_learners xl on xl.id = e.external_learner_id left join contractor_workers cw on cw.id = e.contractor_worker_id
              where e.deleted_at is null and e.status <> 'cancelled' and e.course_id = any(?::uuid[]) order by name",
            ['{'.implode(',', array_merge(...array_map(fn ($c) => array_column($c['lagging'], 'enrollment_id'), $b['courses']))).'}', '{'.implode(',', array_column($b['courses'], 'id')).'}']) : [] as $p) {
            $people[$p->course_id][] = $p;
        }
        foreach ($b['courses'] as $c) {
            $name = "{$c['code']} · {$c['title']}";
            $out[] = [$name, 'TODO EL CURSO', $c['enrolled'], $sum($c['avg_progress']), $c['passed'], $sum($c['pass_rate']), $sum($c['first_attempt_pass_rate']), round($c['avg_active_seconds'] / 3600, 2), $c['not_started'], count($c['lagging']), $c['to_grade'], ''];
            foreach ($people[$c['id']] ?? [] as $p) {
                $out[] = [$name, $p->name, '', (float) $p->progress_pct, $p->status === 'completed' ? 'Sí' : 'No', '', $p->first_pct === null ? '' : (float) $p->first_pct, round((int) $p->active_seconds_total / 3600, 2),
                    $p->started_at === null ? 'Sí' : 'No', $p->lagging ? 'Sí' : 'No', (int) $p->to_grade, $p->last_activity_at ? Carbon::parse($p->last_activity_at)->timezone('America/Lima')->format('d/m/Y H:i') : ''];
            }
        }
        if ($b['courses'] === []) {
            $out[] = ['No tienes cursos publicados asignados'];
        }

        return response(Xlsx::build('Mis cursos', $out, 4), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="mis-cursos.xlsx"']);
    }

    /** @return array{inactive_days: int, start_days: ?int, courses: list<array<string, mixed>>} */
    private function board(): array
    {
        $this->staff();
        $trainer = TrainerAccess::isTrainer();
        $me = (string) auth()->id();
        $days = max(1, (int) LegalParams::number('aul_inactive_learner_days', 7));
        $start = AulaParams::int('aul.enrollment_start_deadline_days');   // P-99: quien aún no empezó tiene su propio plazo
        $courses = DB::select(
            "select c.id, c.code, c.title, c.status,
                    (select count(*) from course_enrollments e where e.course_id = c.id and e.deleted_at is null and e.status <> 'cancelled') as enrolled,
                    (select count(*) from quiz_attempts q join course_enrollments e on e.id = q.enrollment_id where e.course_id = c.id and q.deleted_at is null and q.status = 'submitted') as to_grade
               from courses c where c.deleted_at is null and c.company_id is not null and c.status in ('published', 'closed')"
                .($trainer ? ' and exists (select 1 from trainer_permissions tp where tp.course_id = c.id and tp.trainer_user_id = ? and tp.deleted_at is null)' : '').' order by c.code',
            $trainer ? [$me] : []);
        $ids = array_column($courses, 'id');
        $stats = [];
        foreach ($ids ? DB::select(
            "select e.course_id, round(avg(e.progress_pct), 1) as progress, count(*) filter (where e.status = 'completed') as passed, round(avg(e.active_seconds_total))::int as seconds,
                    count(*) filter (where e.started_at is null and e.status = 'enrolled') as not_started,
                    count(*) filter (where e.status in ('completed', 'failed')) as closed
               from course_enrollments e where e.deleted_at is null and e.status <> 'cancelled' and e.course_id = any(?::uuid[]) group by 1", ['{'.implode(',', $ids).'}']) : [] as $s) {
            $stats[$s->course_id] = $s;
        }
        $first = [];
        foreach ($ids ? DB::select(
            "select e.course_id, count(*) as n, count(*) filter (where q.passed) as ok from quiz_attempts q join course_enrollments e on e.id = q.enrollment_id and e.deleted_at is null and e.status <> 'cancelled'
              where q.deleted_at is null and q.status = 'graded' and q.attempt_number = 1 and e.course_id = any(?::uuid[]) group by 1", ['{'.implode(',', $ids).'}']) : [] as $f) {
            $first[$f->course_id] = $f;
        }
        $lagging = $ids ? DB::select(
            "select e.id, e.course_id, (e.started_at is null) as not_started, e.progress_pct, coalesce(e.last_activity_at, e.enrolled_at) as since,
                    coalesce(w.full_name, xl.first_name || ' ' || xl.last_name, cw.first_name || ' ' || cw.paternal_last_name, 'Participante') as name
               from course_enrollments e left join workers w on w.id = e.worker_id left join external_learners xl on xl.id = e.external_learner_id
               left join contractor_workers cw on cw.id = e.contractor_worker_id
              where e.deleted_at is null and e.status in ('enrolled', 'in_progress') and (e.access_until is null or e.access_until > now())
                and coalesce(e.last_activity_at, e.enrolled_at) < now() - make_interval(days => case when e.started_at is null then ?::int else ?::int end) and e.course_id = any(?::uuid[])
              order by since", [$start ?? $days, $days, '{'.implode(',', $ids).'}']) : [];

        return [
            'inactive_days' => $days, 'start_days' => $start,
            'courses' => array_map(fn ($c) => [
                'id' => $c->id, 'code' => $c->code, 'title' => $c->title, 'enrolled' => (int) $c->enrolled, 'to_grade' => (int) $c->to_grade,
                'avg_progress' => isset($stats[$c->id]) ? (float) $stats[$c->id]->progress : null, 'passed' => (int) ($stats[$c->id]->passed ?? 0), 'not_started' => (int) ($stats[$c->id]->not_started ?? 0),
                // De quienes ya terminaron: aprobados entre aprobados y desaprobados.
                'pass_rate' => ($closed = (int) ($stats[$c->id]->closed ?? 0)) > 0 ? round((int) $stats[$c->id]->passed * 100 / $closed, 1) : null,
                'first_attempt_pass_rate' => isset($first[$c->id]) ? round((int) $first[$c->id]->ok * 100 / (int) $first[$c->id]->n, 1) : null, 'avg_active_seconds' => (int) ($stats[$c->id]->seconds ?? 0),
                'can_message' => TrainerAccess::can($c->id, 'can_message_participants'), 'can_grade' => TrainerAccess::can($c->id, 'can_grade'),
                'lagging' => array_values(array_map(fn ($l) => ['enrollment_id' => $l->id, 'name' => $l->name, 'progress_pct' => (float) $l->progress_pct, 'since' => $l->since, 'not_started' => (bool) $l->not_started,
                    'idle_days' => (int) floor((time() - strtotime($l->since)) / 86400)], array_filter($lagging, fn ($l) => $l->course_id === $c->id))),
            ], $courses),
        ];
    }

    public function messages(string $id): JsonResponse
    {
        $this->course($id);
        $rows = DB::select(
            "select a.occurred_at, a.changes, u.full_name as author from audit_logs a left join users u on u.id = a.actor_user_id
              where a.entity_type = 'courses' and a.entity_id = ? and a.action = 'aul.message_sent' order by a.occurred_at desc limit 50", [$id]);

        return response()->json(['data' => array_map(function ($r) {
            $x = json_decode($r->changes ?? '{}', true) ?: [];

            return ['at' => $r->occurred_at, 'author' => $r->author, 'body' => $x['body'] ?? '', 'recipients' => (int) ($x['recipients'] ?? 0)];
        }, $rows)]);
    }

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $c = $this->course($id);
        $d = $request->validate(['body' => ['required', 'string', 'max:1000'], 'enrollment_ids' => ['nullable', 'array', 'max:500'], 'enrollment_ids.*' => ['uuid']],
            ['body.required' => 'Escribe el mensaje.']);
        // M-AUL §5 trainer_permissions.can_message_participants: el capacitador escribe a sus participantes solo con ese permiso.
        TrainerAccess::require($id, 'can_message_participants', 'No tienes permiso para enviar mensajes a los participantes de este curso.');
        $only = array_values(array_unique($d['enrollment_ids'] ?? []));
        $rows = DB::select(
            "select e.id, e.worker_id, case when e.worker_id is not null then w.user_id else coalesce(xl.user_id, e.user_id) end as user_id
               from course_enrollments e left join workers w on w.id = e.worker_id left join external_learners xl on xl.id = e.external_learner_id and xl.deleted_at is null
              where e.course_id = ? and e.deleted_at is null and e.status in ('enrolled', 'in_progress', 'completed', 'failed')".($only ? ' and e.id = any(?::uuid[])' : ''),
            $only ? [$id, '{'.implode(',', $only).'}'] : [$id]);
        if ($only && count($rows) !== count($only)) {
            $this->fail('enrollment_ids', 'Elige participantes de este curso.');
        }
        $ctx = app(CompanyContext::class);
        $stamp = now()->format('YmdHis').'-'.Str::random(6);
        $title = mb_substr("Mensaje del curso «{$c->title}»", 0, 200);
        $sent = 0;
        foreach ($rows as $r) {
            if (! $r->worker_id && ! $r->user_id) {
                continue;   // sin cuenta ni app: no hay dónde avisarle
            }
            $sent += DB::affectingStatement(
                'insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) on conflict do nothing',
                [$ctx->companyId, 'aul.trainer_message', 'AUL', $r->id, $r->user_id, $r->worker_id, $title, mb_substr($d['body'], 0, 500), $r->worker_id ? '/mi/cursos/'.$r->id : '/inicio', 'normal',
                    "aul.trainer_message:{$stamp}:{$r->id}"]);
        }
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
             values (?, ?, ?, 'user', 'aul.message_sent', 'AUL', 'courses', ?, ?::jsonb)",
            [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $id, json_encode(['body' => mb_substr($d['body'], 0, 1000), 'recipients' => $sent, 'selected' => count($rows)], JSON_UNESCAPED_UNICODE)]);

        return response()->json(['data' => ['sent' => $sent, 'without_account' => count($rows) - $sent]], 201);
    }

    // ───────────── Recomendar curso u oferta (SCR-AUL-16) y bandeja (SCR-AUL-17) ─────────────

    public function targets(): JsonResponse
    {
        $this->staff();
        $offers = DB::select(
            "select o.id, o.course_id, o.title, o.slug, c.code as course_code from course_offers o join courses c on c.id = o.course_id
              where o.deleted_at is null and o.status = 'published' and c.deleted_at is null and c.status = 'published' order by o.title");
        $buyers = DB::select(
            "select ruc, max(name) as name from (
                select buyer_ruc as ruc, buyer_legal_name as name from course_licenses where deleted_at is null
                union all select buyer_ruc, buyer_legal_name from orders where deleted_at is null and buyer_ruc is not null and buyer_type = 'company'
                union all select buyer_company_ruc, buyer_company_name from external_learners where deleted_at is null and buyer_company_ruc is not null
             ) x group by ruc order by 2 nulls last, 1");

        return response()->json(['data' => ['offers' => $offers, 'buyers' => $buyers]]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->staff();
        [$d, $course] = $this->recommendInput($request, true);

        return response()->json(['data' => $this->plan($d, $course, true)]);
    }

    public function recommendExternal(Request $request): JsonResponse
    {
        $this->staff();
        [$d, $course] = $this->recommendInput($request, false);

        return response()->json(['data' => $this->plan($d, $course, false)], 201);
    }

    public function editMessage(Request $request, string $id): JsonResponse
    {
        $this->staff();
        $d = $request->validate(['message' => ['required', 'string', 'max:500']], ['message.required' => 'Escribe el mensaje.']);
        $r = Str::isUuid($id) ? DB::selectOne('select id, status from course_recommendations where id = ? and deleted_at is null', [$id]) : null;
        if (! $r) {
            throw ApiProblem::notFound('La recomendación no existe o es de otra empresa.');
        }
        if (! in_array($r->status, ['suggested', 'approved'], true)) {
            throw new ApiProblem(409, 'conflict', 'Ya enviada', 'Solo se edita el mensaje de una recomendación por aprobar o aprobada que aún no se envía.');
        }

        return response()->json(['data' => $this->records->update(Registry::resource('AUL', 'course_recommendations'), $id, ['message' => trim($d['message'])])]);
    }

    public function approveBatch(Request $request): JsonResponse
    {
        $this->staff();
        $d = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['uuid']], ['ids.required' => 'Elige las recomendaciones que apruebas.']);
        $admin = app(AulAdminController::class);
        $ok = 0;
        $skipped = [];
        foreach (array_values(array_unique($d['ids'])) as $id) {
            try {
                DB::transaction(fn () => $admin->approve($id));   // cada una igual que «Aprobar» (queda aprobada; el envío la publica y avisa)
                $ok++;
            } catch (ApiProblem $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->detail ?? $e->getMessage()];
            }
        }

        return response()->json(['data' => ['approved' => $ok, 'skipped' => $skipped]]);
    }

    /** @return array{0: array, 1: object} */
    private function recommendInput(Request $request, bool $preview): array
    {
        $scopes = $preview ? 'person,position,area,learner,buyer_company' : 'learner,buyer_company';
        $d = $request->validate([
            'course_id' => ['nullable', 'uuid', 'required_without:course_offer_id'], 'course_offer_id' => ['nullable', 'uuid'],
            'target_scope' => ['required', 'in:'.$scopes],
            'worker_id' => ['required_if:target_scope,person', 'nullable', 'uuid'], 'position_id' => ['required_if:target_scope,position', 'nullable', 'uuid'],
            'area_id' => ['required_if:target_scope,area', 'nullable', 'uuid'], 'external_learner_id' => ['required_if:target_scope,learner', 'nullable', 'uuid'],
            'buyer_company_ruc' => ['required_if:target_scope,buyer_company', 'nullable', 'regex:/^(10|15|17|20)\d{9}$/'],
            'message' => ['nullable', 'string', 'max:500'], 'channel' => ['nullable', 'in:in_app,email,whatsapp'],
        ], [
            'course_id.required_without' => 'Elige el curso o la oferta.', 'worker_id.required_if' => 'Elige a la persona.', 'position_id.required_if' => 'Elige el puesto.',
            'area_id.required_if' => 'Elige el área.', 'external_learner_id.required_if' => 'Elige al participante externo.',
            'buyer_company_ruc.required_if' => 'Elige la empresa compradora.', 'buyer_company_ruc.regex' => 'El RUC de la empresa compradora no es válido.',
        ]);
        if (! empty($d['course_offer_id'])) {
            $offer = DB::selectOne("select id, course_id from course_offers where id = ? and deleted_at is null and status = 'published'", [$d['course_offer_id']]);
            if (! $offer) {
                $this->fail('course_offer_id', 'Elige una oferta publicada.');
            }
            if (! empty($d['course_id']) && $d['course_id'] !== $offer->course_id) {
                $this->fail('course_offer_id', 'La oferta es de otro curso.');
            }
            $d['course_id'] = $offer->course_id;
        }
        $course = $this->course($d['course_id']);
        if ($course->status !== 'published') {
            $this->fail('course_id', 'Solo se recomiendan cursos publicados.');
        }
        if (TrainerAccess::isTrainer() && ! DB::selectOne('select 1 as ok from trainer_permissions where course_id = ? and trainer_user_id = ? and deleted_at is null', [$course->id, (string) auth()->id()])) {
            throw ApiProblem::forbidden('Solo recomiendas los cursos que tienes asignados (RN-AUL-35).');
        }

        return [$d, $course];
    }

    /**
     * Destinatarios de la recomendación con los avisos de SCR-AUL-16. En la vista previa no se guarda nada; al recomendar
     * a un participante externo o a una empresa compradora se crea una por destinatario (RN-AUL-34), sin repetir (RN-AUL-26),
     * y por correo o WhatsApp solo con consentimiento de publicidad vigente; sin él, solo en su portal (RN-AUL-29).
     */
    private function plan(array $d, object $course, bool $dry): array
    {
        $scope = $d['target_scope'];
        $channel = $d['channel'] ?? 'in_app';
        $people = [];   // [kind, id, name, consent, approved, enrolled]
        if (in_array($scope, ['person', 'position', 'area'], true)) {
            [$col, $val] = match ($scope) { 'person' => ['w.id', $d['worker_id']], 'position' => ['w.current_position_id', $d['position_id']], default => ['w.current_area_id', $d['area_id']] };
            foreach (DB::select("select w.id, w.full_name as name from workers w where w.deleted_at is null and w.status = 'active' and {$col} = ?", [$val]) as $w) {
                $people[] = ['kind' => 'worker', 'id' => $w->id, 'name' => $w->name, 'consent' => true];
            }
        } elseif ($scope === 'learner') {
            $l = DB::selectOne("select id, first_name || ' ' || last_name as name, marketing_consent from external_learners where id = ? and deleted_at is null and status = 'active'", [$d['external_learner_id']]);
            if (! $l) {
                $this->fail('external_learner_id', 'El participante externo no existe o no está activo.');
            }
            $people[] = ['kind' => 'learner', 'id' => $l->id, 'name' => $l->name, 'consent' => (bool) $l->marketing_consent];
        } else {
            $ruc = $d['buyer_company_ruc'];
            $name = DB::selectOne("select max(n) as n from (select buyer_legal_name as n from course_licenses where buyer_ruc = ? and deleted_at is null
                                    union all select buyer_company_name from external_learners where buyer_company_ruc = ? and deleted_at is null) x", [$ruc, $ruc])?->n;
            // El representante es quien gestiona los cupos de la empresa; si no hay, sus participantes registrados con ese RUC.
            $reps = DB::select("select xl.marketing_consent from external_learners xl where xl.deleted_at is null and xl.status = 'active'
                                  and (xl.user_id in (select manager_user_id from course_licenses where buyer_ruc = ? and deleted_at is null and manager_user_id is not null)
                                       or (xl.buyer_company_ruc = ? and not exists (select 1 from course_licenses where buyer_ruc = ? and deleted_at is null and manager_user_id is not null)))",
                [$ruc, $ruc, $ruc]);
            $people[] = ['kind' => 'buyer', 'id' => $ruc, 'name' => $name ?: "RUC {$ruc}", 'consent' => (bool) array_filter($reps, fn ($r) => $r->marketing_consent), 'buyer_name' => $name];
        }
        $out = ['reached' => count($people), 'to_create' => 0, 'created' => 0, 'approved' => [], 'enrolled' => [], 'duplicated' => [], 'no_consent' => [], 'channel' => $channel];
        $res = Registry::resource('AUL', 'course_recommendations');
        $me = (string) auth()->id();
        foreach ($people as $p) {
            [$approved, $busy] = $this->status($course->id, $p);
            $key = match ($p['kind']) { 'worker' => "worker:{$p['id']}:course:{$course->id}:manual", 'learner' => "learner:{$p['id']}:course:{$course->id}:manual", default => "buyer:{$p['id']}:course:{$course->id}:manual" };
            if ($approved) {
                $out['approved'][] = $p['name'];

                continue;
            }
            if ($busy) {
                $out['enrolled'][] = $p['name'];

                continue;
            }
            if (DB::selectOne("select 1 as ok from course_recommendations where dedupe_key = ? and deleted_at is null and status not in ('expired', 'converted')", [$key])) {
                $out['duplicated'][] = $p['name'];

                continue;
            }
            $ch = $channel;
            if ($ch !== 'in_app' && ! $p['consent']) {
                $out['no_consent'][] = $p['name'];
                $ch = 'in_app';   // RN-AUL-29: sin consentimiento solo se ve en su portal
            }
            $out['to_create']++;
            if ($dry || $p['kind'] === 'worker') {
                continue;   // a trabajadores la crea POST /aul/admin/recommendations
            }
            $this->records->create($res, array_filter([
                'course_id' => $course->id, 'course_offer_id' => $d['course_offer_id'] ?? null,
                'external_learner_id' => $p['kind'] === 'learner' ? $p['id'] : null,
                'buyer_company_ruc' => $p['kind'] === 'buyer' ? $p['id'] : null, 'buyer_company_name' => $p['kind'] === 'buyer' ? ($p['buyer_name'] ?? null) : null,
                'source' => 'manual', 'recommended_by' => $me, 'target_scope' => $p['kind'] === 'buyer' ? 'buyer_company' : 'person',
                'reason_code' => 'manual', 'message' => $d['message'] ?? null, 'channel' => $ch, 'status' => 'sent', 'sent_at' => now()->toIso8601String(), 'dedupe_key' => $key,
            ], fn ($v) => $v !== null));
            $out['created']++;
        }
        foreach (['approved', 'enrolled', 'duplicated', 'no_consent'] as $k) {
            $out[$k] = array_slice($out[$k], 0, 50);
        }

        return $out;
    }

    /** [aprobó con certificado vigente, está matriculado o ya lo compró] (RN-AUL-25). @return array{0: bool, 1: bool} */
    private function status(string $course, array $p): array
    {
        if ($p['kind'] === 'buyer') {
            $bought = (bool) DB::selectOne("select 1 as ok from course_licenses where buyer_ruc = ? and course_id = ? and deleted_at is null and status <> 'refunded'", [$p['id'], $course]);

            return [false, $bought];
        }
        $col = $p['kind'] === 'worker' ? 'worker_id' : 'external_learner_id';
        $approved = (bool) DB::selectOne("select 1 as ok from training_certificates where course_id = ? and {$col} = ? and deleted_at is null and status = 'validated'
                                            and (expires_on is null or expires_on > current_date)", [$course, $p['id']]);
        $busy = (bool) DB::selectOne("select 1 as ok from course_enrollments where course_id = ? and {$col} = ? and deleted_at is null and status <> 'cancelled'", [$course, $p['id']]);
        if (! $busy && $p['kind'] === 'learner') {
            $busy = (bool) DB::selectOne("select 1 as ok from order_items i join orders o on o.id = i.order_id where i.course_id = ? and o.external_learner_id = ? and o.status in ('paid', 'fulfilled')
                                            and i.deleted_at is null and o.deleted_at is null", [$course, $p['id']]);
        }

        return [$approved, $busy];
    }

    // ───────────── apoyo ─────────────

    private function staff(): void
    {
        if (in_array(app(CompanyContext::class)->roleCode, ['worker', 'external_learner'], true)) {
            throw ApiProblem::forbidden('Tus cursos están en «Mis cursos».');
        }
    }

    /** Curso de la empresa; el capacitador solo los que tiene asignados (RN-AUL-03). */
    private function course(string $id): object
    {
        $this->staff();
        $trainer = TrainerAccess::isTrainer();
        $c = Str::isUuid($id) ? DB::selectOne(
            'select c.id, c.code, c.title, c.status, g.name as scale_name from courses c left join grading_scales g on g.id = c.grading_scale_id
              where c.id = ? and c.deleted_at is null and c.company_id is not null'
                .($trainer ? ' and exists (select 1 from trainer_permissions tp where tp.course_id = c.id and tp.trainer_user_id = ? and tp.deleted_at is null)' : ''),
            $trainer ? [$id, (string) auth()->id()] : [$id]) : null;

        return $c ?? throw ApiProblem::notFound('El curso no existe, es de otra empresa o no lo tienes asignado.');
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
