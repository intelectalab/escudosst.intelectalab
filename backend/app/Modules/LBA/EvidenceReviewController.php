<?php

namespace App\Modules\LBA;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Support\Approvers;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de los archivos de evidencia del diagnóstico. El sistema solo valida tipo y peso (y el antivirus, si está encendido):
 * que el archivo sea el correcto lo confirma una persona.
 *  GET  /lba/assessments/{id}/evidence        ítems con archivo, quién lo subió y su revisión
 *  POST /lba/items/{id}/evidence-review       {decision: accepted|observed, notes} (observar exige decir qué corregir)
 *  POST /lba/assessments/{id}/decision        {decision: approve|return, notes} conformidad del comité o supervisor
 *
 * Revisa y aprueba quien tiene lba.baseline_assessments.approve (comité, supervisor, Jefe SST o administrador), y no quien subió
 * el archivo o hizo el diagnóstico (Approvers::secondPerson).
 */
class EvidenceReviewController extends Controller
{
    public function __construct(private RecordsService $records) {}

    public function index(string $id): JsonResponse
    {
        $this->records->find(Registry::resource('LBA', 'baseline_assessments'), $id);
        $rows = DB::select(
            "select i.id, i.item_code, i.lineament_name, i.question, i.result, i.evidence_notes, i.evidence_file_id as file_id, f.original_name as file_name, f.mime_type as file_mime,
                    coalesce(i.evidence_status, 'pending') as status, i.evidence_review_notes as review_notes, i.evidence_reviewed_at as reviewed_at,
                    up.full_name as uploaded_by_name, rv.full_name as reviewed_by_name,
                    f.uploaded_by is not null and f.uploaded_by = ? as mine,
                    f.uploaded_by is not null and f.uploaded_by = i.evidence_reviewed_by as self_reviewed
               from baseline_items i join files f on f.id = i.evidence_file_id
               left join users up on up.id = f.uploaded_by left join users rv on rv.id = i.evidence_reviewed_by
              where i.assessment_id = ? and i.deleted_at is null and i.result in ('compliant', 'partial') order by i.sort_order, i.item_code",
            [(string) auth()->id(), $id]
        );

        $can = in_array('lba.baseline_assessments.approve', Permissions::effective(), true);

        return response()->json(['data' => $rows, 'can_review' => $can, 'others' => Approvers::names('lba.baseline_assessments.approve')]);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['decision' => ['required', 'in:approve,return'], 'notes' => ['nullable', 'string', 'max:2000']]);
        $row = $this->records->update(Registry::resource('LBA', 'baseline_assessments'), $id, $d['decision'] === 'approve'
            ? ['status' => 'approved'] : ['status' => 'draft', 'review_notes' => trim((string) ($d['notes'] ?? ''))]);

        return response()->json(['data' => $row]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $res = Registry::resource('LBA', 'baseline_items');
        $item = $this->records->find($res, $id);
        $d = $request->validate(['decision' => ['required', 'in:accepted,observed'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $notes = trim((string) ($d['notes'] ?? ''));
        if ($d['decision'] === 'observed' && mb_strlen($notes) < 5) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Escribe qué se debe corregir en la evidencia.', ['errors' => ['notes' => ['Escribe qué se debe corregir en la evidencia.']]]);
        }
        if (! $item['evidence_file_id']) {
            throw new ApiProblem(409, 'conflict', 'Sin archivo', 'Este ítem no tiene archivo de evidencia para revisar.');
        }
        // Por el motor de registros: valida alcance y que el diagnóstico siga abierto, y queda en la bitácora.
        request()->attributes->set('lba_evidence_review', ['item' => $id, 'decision' => $d['decision'], 'notes' => $notes ?: null]);
        try {
            DB::transaction(function () use ($res, $id, $item, $d) {
                $this->records->update($res, $id, ['evidence_file_id' => $item['evidence_file_id']]);
                if ($d['decision'] === 'accepted') {
                    $by = DB::selectOne('select uploaded_by from files where id = ?', [$item['evidence_file_id']])?->uploaded_by;
                    Approvers::secondPerson('lba.baseline_assessments.approve', [$by], 'Tú subiste este archivo', 'LBA', 'baseline_items', $id);
                }
            });
        } finally {
            request()->attributes->remove('lba_evidence_review');
        }

        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
             values (?, ?, ?, 'user', ?, 'LBA', 'baseline_items', ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $d['decision'] === 'accepted' ? 'approve' : 'return', $id,
                json_encode(['evidence_status' => ['from' => $item['evidence_status'], 'to' => $d['decision']], 'notes' => $notes ?: null], JSON_UNESCAPED_UNICODE),
                $request->ip(), mb_substr((string) $request->userAgent(), 0, 300)]
        );

        return response()->json(['data' => ['id' => $id, 'status' => $d['decision']]]);
    }
}
