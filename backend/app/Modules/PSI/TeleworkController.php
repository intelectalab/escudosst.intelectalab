<?php

namespace App\Modules\PSI;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Auth\Scope;
use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\ACR\AutoAction;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\ImprovementRules;
use App\Modules\TRB\WorkerSelf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Autoevaluación del puesto de teletrabajo (Ley 31572, D.S. 009-2026-TR y R.M. 051-2026-TR; ESC-PSI-05, RN-PSI-07). El formulario
 * oficial lo sube la empresa: el sistema no inventa sus preguntas.
 *  GET  /psi/telework               asignaciones con su paso y trabajadores a quienes se puede asignar
 *  POST /psi/telework               asigna {worker_ids[], instruction, form_file_id}
 *  POST /psi/telework/{id}/visit    evaluación del espacio por el empleador {mode, scheduled_at}, con el aviso mínimo P-79
 *  POST /psi/telework/{id}/close    resultado {risk_level, findings…}; un riesgo alto exige responsable y fecha
 *  GET  /me/worker/telework/{id}    lo que ve el trabajador; /form descarga el formulario
 *  POST /me/worker/telework/{id}/instructed  confirma que recibió la instrucción
 *  POST /me/worker/telework/{id}/submit      envía el formulario lleno {file}
 */
class TeleworkController extends Controller
{
    public function index(): JsonResponse
    {
        $this->can('psi.ergonomic_assessments.read');
        $rows = DB::select(
            "select e.id, e.worker_id, w.full_name as worker, p.name as position, e.assessed_on, e.risk_level, e.findings, e.file_id, e.status, e.checklist, c.code as action_code, c.status as action_status
               from ergonomic_assessments e join workers w on w.id = e.worker_id left join positions p on p.id = e.position_id left join corrective_actions c on c.id = e.corrective_action_id
              where e.method = ? and e.deleted_at is null".Scope::andTable('ergonomic_assessments', 'e').' order by e.created_at desc limit 300', [StandingRest::TELEWORK]);
        foreach ($rows as $r) {
            $r->steps = $this->steps($r);
            $r->state = $this->state($r);
            unset($r->checklist);
        }

        return response()->json(['data' => [
            'form' => LegalParams::text('telework.self_assessment_form', 'R.M. 051-2026-TR'), 'notice_hours' => self::noticeHours(), 'items' => $rows,
            'can_assign' => self::canAssign(), 'can_edit' => in_array('psi.ergonomic_assessments.update', Permissions::effective(), true),
        ]]);
    }

    public function store(Request $request, RecordsService $records): JsonResponse
    {
        $this->can(self::canAssign() ? 'psi.ergonomic_assessments.read' : 'psi.ergonomic_assessments.update');
        $d = $request->validate(['worker_ids' => ['required', 'array', 'min:1', 'max:200'], 'worker_ids.*' => ['uuid', 'distinct'], 'instruction' => ['required', 'string', 'min:20', 'max:5000'],
            'form_file_id' => ['required', 'uuid']], ['worker_ids.required' => 'Elige al menos un trabajador.', 'instruction.required' => 'Escribe la instrucción para llenar el formulario.',
                'instruction.min' => 'La instrucción es muy corta: explica cómo se llena el formulario.', 'form_file_id.required' => 'Sube el formulario oficial.']);
        $file = DB::selectOne('select id, original_name from files where id = ? and deleted_at is null', [$d['form_file_id']])
            ?? throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'El formulario no existe: vuelve a subirlo.', ['errors' => ['form_file_id' => ['Sube el formulario oficial.']]]);
        $made = 0;
        $skipped = [];
        DB::transaction(function () use ($d, $file, $records, &$made, &$skipped) {
            foreach ($d['worker_ids'] as $wid) {
                $w = DB::selectOne("select id, full_name, user_id, current_position_id, current_area_id from workers where id = ? and status in ('active', 'on_leave') and deleted_at is null".Scope::andTable('workers', 'workers'), [$wid])
                    ?? throw ApiProblem::notFound('Uno de los trabajadores no existe o no está activo.');
                if (DB::selectOne("select 1 as ok from ergonomic_assessments where worker_id = ? and method = ? and status = 'draft' and deleted_at is null", [$wid, StandingRest::TELEWORK])) {
                    $skipped[] = $w->full_name;

                    continue;
                }
                $row = ImprovementRules::special(fn () => $records->create(Registry::resource('PSI', 'ergonomic_assessments'), array_filter([
                    'position_id' => $w->current_position_id, 'worker_id' => $wid, 'area_id' => $w->current_area_id, 'method' => StandingRest::TELEWORK,
                    'assessed_on' => now('America/Lima')->toDateString(), 'assessor_user_id' => (string) auth()->id(), 'status' => 'draft',
                ], fn ($x) => $x !== null)));
                $this->save($row['id'], ['instruction' => trim($d['instruction']), 'form_file_id' => $file->id, 'form_name' => $file->original_name, 'assigned_at' => now()->toIso8601String()]);
                $this->notifyWorker($w, $row['id'], 'psi.telework_assigned', 'Autoevaluación de tu teletrabajo', 'Lee la instrucción, llena el formulario y envíalo desde tu app.', 'psi.telework_assigned:'.$row['id']);
                $made++;
            }
        });

        return response()->json(['data' => ['created' => $made, 'skipped' => $skipped]], 201);
    }

    public function visit(Request $request, string $id): JsonResponse
    {
        $this->can('psi.ergonomic_assessments.update');
        $e = $this->find($id);
        $this->open($e);
        $d = $request->validate(['mode' => ['required', 'in:physical,digital'], 'scheduled_at' => ['required', 'date']],
            ['mode.required' => 'Indica si la evaluación es física o digital.', 'scheduled_at.required' => 'Indica la fecha y la hora.']);
        $at = Carbon::parse($d['scheduled_at'], 'America/Lima');
        $hours = self::noticeHours();
        if ($at->lt(now()->addHours($hours))) {
            $m = "La evaluación del espacio se avisa con {$hours} horas de anticipación como mínimo (D.S. 009-2026-TR): elige una fecha posterior.";
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $m, ['errors' => ['scheduled_at' => [$m]]]);
        }
        $this->save($id, ['visit' => ['mode' => $d['mode'], 'scheduled_at' => $at->toIso8601String(), 'notified_at' => now()->toIso8601String()]]);
        $w = DB::selectOne('select id, user_id from workers where id = ?', [$e->worker_id]);
        $this->notifyWorker($w, $id, 'psi.telework_visit', 'Evaluación de tu espacio de teletrabajo', ($d['mode'] === 'physical' ? 'Visitarán' : 'Revisarán por medio digital').' tu espacio de trabajo el '
            .$at->copy()->setTimezone('America/Lima')->format('d/m/Y H:i').'.', 'psi.telework_visit:'.$id.':'.$at->format('YmdHi'));

        return response()->json(['data' => ['ok' => true]]);
    }

    public function close(Request $request, string $id, RecordsService $records): JsonResponse
    {
        $this->can('psi.ergonomic_assessments.update');
        $e = $this->find($id);
        $this->open($e);
        if (empty($this->steps($e)['submitted_at'])) {
            throw new ApiProblem(409, 'conflict', 'Falta el formulario', 'El trabajador aún no envía su autoevaluación.');
        }
        $d = $request->validate(['risk_level' => ['required', 'in:low,medium,high,very_high'], 'findings' => ['required', 'string', 'max:3000'], 'recommendations' => ['nullable', 'string', 'max:3000'],
            'responsible_user_id' => ['nullable', 'uuid', 'required_if:risk_level,high,very_high'], 'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'required_if:risk_level,high,very_high']],
            ['risk_level.required' => 'Indica el nivel de riesgo.', 'findings.required' => 'Resume lo que encontraste.', 'responsible_user_id.required_if' => 'Un riesgo alto necesita un responsable de la mejora.',
                'due_on.required_if' => 'Un riesgo alto necesita una fecha límite.', 'due_on.after_or_equal' => 'La fecha límite debe ser hoy o posterior.']);
        $company = app(CompanyContext::class)->companyId;
        if (! empty($d['responsible_user_id']) && ! DB::selectOne("select 1 as ok from memberships where user_id = ? and company_id = ? and status = 'active' and deleted_at is null", [$d['responsible_user_id'], $company])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige un responsable de la empresa.', ['errors' => ['responsible_user_id' => ['Elige un responsable de la empresa.']]]);
        }
        $action = DB::transaction(function () use ($d, $e, $id, $company, $records) {
            $action = null;
            if (in_array($d['risk_level'], ['high', 'very_high'], true)) {
                $w = DB::selectOne('select full_name from workers where id = ?', [$e->worker_id]);
                $action = AutoAction::create($company, 'other', $id, mb_substr("Mejorar el espacio de teletrabajo de {$w->full_name}", 0, 300), ($d['recommendations'] ?? null) ?: $d['findings'],
                    $d['responsible_user_id'], $d['due_on'], $d['risk_level'] === 'very_high' ? 'critical' : 'high', null, $e->area_id);
                DB::update('update ergonomic_assessments set corrective_action_id = ? where id = ?', [$action, $id]);
            }
            ImprovementRules::special(fn () => $records->update(Registry::resource('PSI', 'ergonomic_assessments'), $id,
                ['risk_level' => $d['risk_level'], 'findings' => $d['findings'], 'recommendations' => $d['recommendations'] ?? null, 'status' => 'completed']));
            $this->save($id, ['closed_at' => now()->toIso8601String()]);

            return $action;
        });

        return response()->json(['data' => ['corrective_action_id' => $action]]);
    }

    // ── Trabajador ───────────────────────────────────────────────────────────

    public function mine(string $id): JsonResponse
    {
        $e = $this->own($id);
        $s = $this->steps($e);

        return response()->json(['data' => ['id' => $e->id, 'form' => LegalParams::text('telework.self_assessment_form', 'R.M. 051-2026-TR'), 'instruction' => $s['instruction'] ?? '', 'form_name' => $s['form_name'] ?? '',
            'instructed_at' => $s['instructed_at'] ?? null, 'submitted_at' => $s['submitted_at'] ?? null, 'visit' => $s['visit'] ?? null, 'closed' => $e->status !== 'draft']]);
    }

    public function form(string $id): mixed
    {
        $s = $this->steps($this->own($id));
        $f = DB::selectOne('select bucket, object_key, mime_type, original_name from files where id = ? and deleted_at is null', [$s['form_file_id'] ?? null]);
        if (! $f || ! app(FileStorage::class)->exists($f->bucket, $f->object_key)) {
            throw ApiProblem::notFound('El formulario ya no está disponible: pídelo a tu empresa.');
        }

        return response(app(FileStorage::class)->get($f->bucket, $f->object_key), 200, ['Content-Type' => $f->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^\w.\- ]+/u', '_', (string) $f->original_name).'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function instructed(string $id): JsonResponse
    {
        $e = $this->own($id);
        $this->open($e);
        if (empty($this->steps($e)['instructed_at'])) {
            $this->save($id, ['instructed_at' => now()->toIso8601String(), 'instructed_by' => (string) auth()->id()]);
        }

        return $this->mine($id);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $e = $this->own($id);
        $this->open($e);
        $s = $this->steps($e);
        if (empty($s['instructed_at'])) {
            throw new ApiProblem(409, 'conflict', 'Falta la instrucción', 'Primero confirma que recibiste la instrucción para llenar el formulario.');
        }
        if (! empty($s['submitted_at'])) {
            throw new ApiProblem(409, 'conflict', 'Ya lo enviaste', 'Tu autoevaluación ya fue enviada.');
        }
        $d = $request->validate(['file_id' => ['required', 'uuid']], ['file_id.required' => 'Adjunta el formulario lleno.']);
        $uid = (string) auth()->id();
        if (! DB::update("update files set module_code = 'PSI', entity_type = 'ergonomic_assessments', entity_id = ? where id = ? and coalesce(created_by, uploaded_by) = ? and entity_id is null and deleted_at is null", [$id, $d['file_id'], $uid])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Adjunta otra vez el formulario lleno.', ['errors' => ['file_id' => ['Adjunta el formulario lleno.']]]);
        }
        DB::update('update ergonomic_assessments set file_id = ?, assessed_on = ?, updated_by = ? where id = ?', [$d['file_id'], now('America/Lima')->toDateString(), $uid, $id]);
        $this->save($id, ['submitted_at' => now()->toIso8601String()]);
        $assessor = DB::selectOne('select e.assessor_user_id, w.full_name from ergonomic_assessments e join workers w on w.id = e.worker_id where e.id = ?', [$id]);
        if ($assessor->assessor_user_id) {
            DB::insert("insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
                        values (?, 'psi.telework_submitted', 'PSI', ?, ?, 'Autoevaluación de teletrabajo recibida', ?, '/m/psi#teletrabajo', 'normal', ?) on conflict do nothing",
                [app(CompanyContext::class)->companyId, $id, $assessor->assessor_user_id, "{$assessor->full_name} envió su formulario: revísalo y registra el resultado.", 'psi.telework_submitted:'.$id]);
        }

        return $this->mine($id);
    }

    // ─────────────────────────────────────────────────────────────────────────

    private static function noticeHours(): int
    {
        return (int) LegalParams::number('telework.risk_assessment_notice_hours', 48);
    }

    private function steps(object $e): array
    {
        $s = json_decode((string) $e->checklist, true);

        return is_array($s) && ! array_is_list($s) ? $s : [];
    }

    private function state(object $e): string
    {
        $s = $this->steps($e);

        return match (true) {
            $e->status !== 'draft' => 'closed',
            ! empty($s['submitted_at']) => 'submitted',
            ! empty($s['instructed_at']) => 'instructed',
            default => 'assigned',
        };
    }

    private function save(string $id, array $patch): void
    {
        DB::update("update ergonomic_assessments set checklist = case when jsonb_typeof(checklist) = 'object' then checklist else '{}'::jsonb end || ?::jsonb where id = ?", [json_encode($patch, JSON_UNESCAPED_UNICODE), $id]);
    }

    private function find(string $id): object
    {
        return (Str::isUuid($id) ? DB::selectOne('select e.* from ergonomic_assessments e where e.id = ? and e.method = ? and e.deleted_at is null'.Scope::andTable('ergonomic_assessments', 'e'), [$id, StandingRest::TELEWORK]) : null)
            ?? throw ApiProblem::notFound('La autoevaluación no existe.');
    }

    /** La del propio trabajador: el identificador de otra persona responde como si no existiera. */
    private function own(string $id): object
    {
        $w = WorkerSelf::row();
        if (! WorkerSelf::usable('PSI')) {
            throw new ApiProblem(403, 'module_not_in_plan', 'No disponible', 'Esta sección no está activa en tu empresa.', ['module' => 'PSI']);
        }

        return (Str::isUuid($id) ? DB::selectOne('select * from ergonomic_assessments where id = ? and worker_id = ? and method = ? and deleted_at is null', [$id, $w->id, StandingRest::TELEWORK]) : null)
            ?? throw ApiProblem::notFound('Esa autoevaluación no es tuya o ya no existe.');
    }

    private function open(object $e): void
    {
        if ($e->status !== 'draft') {
            throw new ApiProblem(409, 'conflict', 'Autoevaluación cerrada', 'Ya se registró el resultado de esta autoevaluación.');
        }
    }

    private function notifyWorker(object $w, string $id, string $event, string $title, string $body, string $dedupe): void
    {
        DB::insert("insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, recipient_worker_id, title, body, link, priority, dedupe_key)
                    values (?, ?, 'PSI', ?, ?, ?, ?, ?, ?, 'normal', ?) on conflict do nothing",
            [app(CompanyContext::class)->companyId, $event, $id, $w->user_id, $w->id, $title, $body, '/mi/teletrabajo/'.$id, $dedupe]);
    }

    /** DA-59: Recursos Humanos (quien edita el legajo) asigna; el Jefe SST también, y es quien revisa. */
    private static function canAssign(): bool
    {
        return array_intersect(['psi.ergonomic_assessments.update', 'trb.workers.update'], Permissions::effective()) !== [];
    }

    private function can(string $p): void
    {
        if (app(CompanyContext::class)->roleCode === 'worker') {
            throw ApiProblem::forbidden('Tus autoevaluaciones están en tu app, en Pendientes.');   // el rol lee PSI para lo suyo, que llega por /me/worker
        }
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no gestiona las autoevaluaciones de teletrabajo.');
        }
    }
}
