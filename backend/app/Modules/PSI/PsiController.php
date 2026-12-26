<?php

namespace App\Modules\PSI;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Modules\ACR\AutoAction;
use App\Modules\REC\Rules\WorkerRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Encuesta psicosocial anónima (M-PSI):
 *  GET  /psi/surveys/{id}/link                         enlace público y avance (con sesión)
 *  GET  /public/psi/{company}/{survey}/{sig}           preguntas de la encuesta (sin sesión; enlace firmado)
 *  POST /public/psi/{company}/{survey}/{sig}           responder: {document, answers{item: 0..4}}
 */
class PsiController extends Controller
{
    public function link(string $id): JsonResponse
    {
        if (! in_array('psi.psychosocial_surveys.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden();
        }
        $s = Str::isUuid($id) ? DB::selectOne('select id, status from psychosocial_surveys where id = ? and deleted_at is null', [$id]) : null;
        if (! $s) {
            throw ApiProblem::notFound('La encuesta no existe o es de otra empresa.');
        }
        $company = app(CompanyContext::class)->companyId;
        $n = (int) DB::selectOne('select count(*) as n from psychosocial_responses where survey_id = ? and deleted_at is null', [$id])->n;
        $workers = (int) DB::selectOne("select count(*) as n from workers where deleted_at is null and status in ('active','on_leave')")->n;

        return response()->json(['data' => [
            'url' => PsychosocialSurvey::publicUrl($company, $id), 'status' => $s->status, 'responses' => $n, 'workers' => $workers,
            'min_group' => (int) LegalParams::number('psychosocial_min_responses_report', 5),
        ]]);
    }

    /** M-PSI §11: resultados psicosociales agregados (general y por área con el mínimo de respuestas) en Excel. Sin datos de personas. */
    public function resultsXlsx(string $id): Response
    {
        if (! in_array('psi.psychosocial_surveys.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve las encuestas psicosociales.');
        }
        $s = DB::selectOne('select id, title, starts_on, ends_on, status, results from psychosocial_surveys where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('La encuesta no existe.');
        $res = json_decode((string) $s->results, true);
        if (! $res) {
            throw new ApiProblem(409, 'conflict', 'Sin resultados', 'Los resultados se calculan al cerrar la encuesta.');
        }
        $levels = ['low' => 'Bajo', 'medium' => 'Medio', 'high' => 'Alto', 'very_high' => 'Muy alto'];
        $lv = fn ($l) => $levels[$l] ?? (string) $l;
        $out = [['RESULTADOS PSICOSOCIALES AGREGADOS'], [$s->title.' · del '.date('d/m/Y', strtotime($s->starts_on)).' al '.date('d/m/Y', strtotime($s->ends_on))],
            ['Respuestas: '.(int) $res['responses'].' · Mínimo por grupo para mostrar resultados: '.(int) $res['min_group'].' · Encuesta anónima: no contiene datos de personas.'], []];
        if (! ($res['shown'] ?? false)) {
            $out[] = ['Hubo menos respuestas que el mínimo: para proteger el anonimato no se muestran resultados.'];
        } else {
            $head = ['Dimensión', 'General (%)', 'Nivel'];
            foreach ($res['areas'] as $a) {
                array_push($head, $a['area'].' (%)', 'Nivel');
            }
            $out[] = $head;
            foreach ($res['dimensions'] as $i => $dim) {
                $row = [$dim['name'], $dim['score'], $lv($dim['level'])];
                foreach ($res['areas'] as $a) {
                    $ad = $a['dimensions'][$i] ?? null;
                    array_push($row, $ad['score'] ?? null, $lv($ad['level'] ?? ''));
                }
                $out[] = $row;
            }
            if (($res['hidden_responses'] ?? 0) > 0) {
                $out[] = [];
                $out[] = [$res['hidden_responses'].' respuesta(s) de áreas con menos del mínimo cuentan en el general pero no se muestran por área.'];
            }
        }

        return response(Xlsx::build('Resultados', $out, 5), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="resultados-psicosociales.xlsx"',
        ]);
    }

    /** GET /psi/surveys/{id}/follow-up — sesiones del comité para presentar los resultados, punto de acta, acciones y próximo monitoreo. */
    public function followUp(string $id): JsonResponse
    {
        $this->canPsi('psi.psychosocial_surveys.read');
        $s = DB::selectOne('select id, company_id, committee_meeting_id, reported_on, status from psychosocial_surveys where id = ? and deleted_at is null', [$id])
            ?? throw ApiProblem::notFound('La encuesta no existe.');
        $committee = DB::selectOne('select sst_model from companies where id = ?', [$s->company_id])?->sst_model === 'committee' && LegalParams::flag('psychosocial.report_to_committee', true);

        return response()->json(['data' => [
            'needs_meeting' => $committee,
            'meetings' => $committee && $s->status === 'closed' ? DB::select(
                "select m.id, c.name as committee, (m.held_at at time zone 'America/Lima')::date as held_on from committee_meetings m join committees c on c.id = m.committee_id
                  where m.deleted_at is null and m.status in ('held', 'minutes_draft') and m.quorum_reached order by m.held_at desc nulls last limit 20") : [],
            'presented' => $s->committee_meeting_id ? DB::selectOne("select m.id, c.name as committee, (m.held_at at time zone 'America/Lima')::date as held_on from committee_meetings m join committees c on c.id = m.committee_id where m.id = ?", [$s->committee_meeting_id]) : null,
            'actions' => DB::select("select a.id, a.code, a.title, a.status, a.due_on, u.full_name as responsible from corrective_actions a left join users u on u.id = a.responsible_user_id
                                      where a.source_type = 'other' and a.source_id = ? and a.deleted_at is null order by a.created_at", [$id]),
            'can_act' => in_array('psi.psychosocial_surveys.update', Permissions::effective(), true) && in_array($s->status, ['closed', 'reported'], true),
            'monitoring' => PsychosocialMonitoring::status(),
        ]]);
    }

    /** POST /psi/surveys/{id}/actions — medida de mejora del monitoreo, con responsable y plazo; se sigue en Acciones correctivas. */
    public function action(Request $request, string $id): JsonResponse
    {
        $this->canPsi('psi.psychosocial_surveys.update');
        $s = DB::selectOne('select id, title, status from psychosocial_surveys where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('La encuesta no existe.');
        if (! in_array($s->status, ['closed', 'reported'], true)) {
            throw new ApiProblem(409, 'conflict', 'Sin resultados', 'Las medidas se registran cuando la encuesta está cerrada.');
        }
        $d = $request->validate(['title' => ['required', 'string', 'min:5', 'max:300'], 'responsible_user_id' => ['required', 'uuid'], 'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']],
            ['title.required' => 'Escribe la medida.', 'title.min' => 'Describe un poco más la medida.', 'responsible_user_id.required' => 'Elige un responsable.', 'due_on.required' => 'Indica la fecha límite.',
                'due_on.after_or_equal' => 'La fecha límite debe ser hoy o posterior.']);
        $company = app(CompanyContext::class)->companyId;
        if (! DB::selectOne("select 1 as ok from memberships where user_id = ? and company_id = ? and status = 'active' and deleted_at is null", [$d['responsible_user_id'], $company])) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige un responsable de la empresa.', ['errors' => ['responsible_user_id' => ['Elige un responsable de la empresa.']]]);
        }
        $action = DB::transaction(fn () => AutoAction::create($company, 'other', $id, trim($d['title']), "Medida del monitoreo psicosocial «{$s->title}».", $d['responsible_user_id'], $d['due_on']));

        return response()->json(['data' => ['id' => $action]], 201);
    }

    private function canPsi(string $permission): void
    {
        if (app(CompanyContext::class)->roleCode === 'worker') {
            throw ApiProblem::forbidden('Tu rol no ve el seguimiento de las encuestas.');   // el rol lee PSI para lo suyo, que llega por /me/worker
        }
        if (! in_array($permission, Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no puede hacer esto en las encuestas psicosociales.');
        }
    }

    public function show(string $company, string $survey, string $sig): JsonResponse
    {
        return $this->inCompany($company, $survey, $sig, function (object $s) {
            $c = DB::selectOne('select coalesce(trade_name, legal_name) as name from companies where id = ?', [$s->company_id]);
            $open = $this->isOpen($s);

            return response()->json(['data' => [
                'title' => $s->title, 'company' => $c?->name, 'open' => $open, 'status' => $s->status, 'ends_on' => $s->ends_on,
                'questions' => $open ? json_decode((string) $s->questions, true) : null,
            ]]);
        });
    }

    public function answer(Request $request, string $company, string $survey, string $sig): JsonResponse
    {
        $data = $request->validate([
            'document' => ['required', 'string', 'max:20'],
            'answers' => ['required', 'array'],
        ], [], ['document' => 'documento', 'answers' => 'respuestas']);

        // Ethical hacking: el mensaje «documento no encontrado» permitiría probar qué DNI trabajan en la empresa. Tras 10
        // documentos no encontrados desde un mismo lugar en una hora, se deja de responder.
        $missKey = 'psi_miss:'.hash('sha256', $request->ip().'|'.$survey);
        if ((int) Cache::get($missKey, 0) >= 10) {
            throw new ApiProblem(429, 'too_many_requests', 'Demasiados intentos', 'Hubo muchos documentos no encontrados. Vuelve a intentarlo en una hora o consulta con el área de SST.');
        }

        return $this->inCompany($company, $survey, $sig, function (object $s) use ($data, $missKey) {
            if (! $this->isOpen($s)) {
                throw new ApiProblem(409, 'conflict', 'La encuesta no está abierta', 'Esta encuesta ya cerró o todavía no empieza.');
            }
            $answers = PsychosocialSurvey::answers($s, $data['answers']);
            $doc = strtoupper((string) preg_replace('/[\s.\-]/', '', $data['document']));
            $w = null;
            foreach (['DNI', 'CE', 'PTP', 'PASSPORT', 'OTHER'] as $type) {
                $w = DB::selectOne("select id, current_site_id, current_area_id from workers
                                     where deleted_at is null and status in ('active','on_leave') and document_number_hash = decode(?, 'hex')",
                    [WorkerRules::documentHash($type, $doc)]);
                if ($w) {
                    break;
                }
            }
            if (! $w) {
                Cache::add($missKey, 0, now()->addHour());
                Cache::increment($missKey);
                throw new ApiProblem(422, 'validation_failed', 'No encontramos ese documento',
                    'Ese documento no corresponde a un trabajador activo de la empresa. Revísalo o consulta con el área de SST.',
                    ['errors' => ['document' => ['Documento no encontrado entre los trabajadores.']]]);
            }
            // Sin worker_id (RN-PSI-01): solo sede y área para los resultados agregados.
            PsychosocialSurvey::store($s, $w, $answers);

            return response()->json(['data' => ['ok' => true]], 201);
        });
    }

    private function isOpen(object $s): bool
    {
        $today = now('America/Lima')->toDateString();

        return $s->status === 'open' && (! $s->starts_on || $s->starts_on <= $today) && (! $s->ends_on || $s->ends_on >= $today);
    }

    /** Valida la firma del enlace y ejecuta con el contexto RLS de esa empresa (transacción propia). */
    private function inCompany(string $company, string $survey, string $sig, callable $fn): JsonResponse
    {
        if (! Str::isUuid($company) || ! Str::isUuid($survey) || ! hash_equals(PsychosocialSurvey::signature($company, $survey), $sig)) {
            throw ApiProblem::notFound('El enlace de la encuesta no es válido.');
        }

        return DB::transaction(function () use ($company, $survey, $fn) {
            DbContext::setCompany($company);
            $s = DB::selectOne('select * from psychosocial_surveys where id = ? and deleted_at is null', [$survey]);
            if (! $s) {
                throw ApiProblem::notFound('El enlace de la encuesta no es válido.');
            }

            return $fn($s);
        });
    }
}
