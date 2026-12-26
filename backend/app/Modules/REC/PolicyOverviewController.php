<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\NOT\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Política SST (M-POL):
 *  GET /pol/overview            SCR-POL-01: versión vigente con firma y fechas, % de trabajadores que firmaron el cargo, «revisión
 *                               pendiente» (RN-POL-08), versiones en trámite con sus principios marcados y la lista de principios
 *                               del art. 23 (parámetro pol_policy_principles, RN-POL-01)
 *  GET /public/verify/policy/{company}/{id}  verificación pública del afiche (QR): empresa, título, versión, estado y fechas; sin el texto
 */
class PolicyOverviewController extends Controller
{
    /**
     * GET/PUT /pol/settings {objective_amber_pct} — RN-POL-07: umbral ámbar de las metas de la empresa (% de la meta desde el
     * que la meta va «en camino»); el cambio queda con vigencia e historial en los parámetros de la empresa.
     */
    public function settings(\Illuminate\Http\Request $request): JsonResponse
    {
        if ($request->isMethod('put')) {
            if (! in_array('pol.sst_objectives.update', Permissions::effective(), true)) {
                throw ApiProblem::forbidden('Tu rol no cambia el umbral de las metas.');
            }
            $d = $request->validate(['objective_amber_pct' => ['required', 'integer', 'min:1', 'max:99']]);
            \App\Core\Support\LegalParams::setForCompany('objective_amber_pct', (string) $d['objective_amber_pct']);
            DB::transaction(fn () => \App\Modules\REC\Rules\DocsFieldRules::refreshKpiTargets());
        } elseif (! in_array('pol.sst_policies.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve la política SST.');
        }

        return response()->json(['data' => ['objective_amber_pct' => (int) \App\Core\Support\LegalParams::number('objective_amber_pct', 70)]]);
    }

    public function overview(): JsonResponse
    {
        if (! in_array('pol.sst_policies.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve la política SST.');
        }
        $rows = DB::select(
            "select p.id, p.version_number, p.title, p.status, p.effective_on, p.review_due_on, p.approved_at, p.principles_checklist, p.document_version_id, u.full_name as approved_by
               from sst_policies p left join users u on u.id = p.approved_by where p.deleted_at is null order by p.version_number desc");
        $counts = [];
        foreach (DB::select('select sst_policy_id, count(*) as n from policy_comments where deleted_at is null group by sst_policy_id') as $cnt) {
            $counts[$cnt->sst_policy_id] = (int) $cnt->n;
        }
        foreach ($rows as $r) {
            $v = $r->principles_checklist;
            for ($i = 0; $i < 2 && is_string($v); $i++) {
                $v = json_decode($v, true);
            }
            $r->principles_checklist = is_array($v) ? $v : [];
            $r->comments_count = $counts[$r->id] ?? 0;
        }
        $cur = collect($rows)->first(fn ($r) => in_array($r->status, ['current', 'review_required'], true));
        $ack = null;
        if ($cur) {
            $active = (int) DB::selectOne("select count(*) as n from workers where deleted_at is null and status = 'active'")->n;
            $signed = $cur->document_version_id ? (int) DB::selectOne(
                "select count(distinct k.worker_id) as n from document_acknowledgements k join workers w on w.id = k.worker_id and w.status = 'active' and w.deleted_at is null
                  where k.document_version_id = ?", [$cur->document_version_id])->n : 0;
            $ack = ['active' => $active, 'signed' => $signed, 'pct' => $active ? (int) round($signed * 100 / $active) : null];
            $cur->review_pending = $cur->status === 'review_required' || ($cur->review_due_on && $cur->review_due_on < now('America/Lima')->format('Y-m-d'));
        }
        $perms = Permissions::effective();

        return response()->json(['data' => [
            'current' => $cur,
            'acknowledgements' => $ack,
            'drafts' => array_values(array_filter($rows, fn ($r) => in_array($r->status, ['draft', 'in_review', 'approved'], true))),
            'principles' => LegalParams::list('pol_policy_principles'),
            'amber_pct' => (int) LegalParams::number('objective_amber_pct', 70),
            'can_approve' => in_array('pol.sst_policies.approve', $perms, true),
            'can_comment' => (bool) array_intersect(['pol.sst_policies.comment', 'pol.sst_policies.update', 'pol.sst_policies.approve'], $perms),
        ]]);
    }

    /** GET /pol/objectives/{id}/sources — con qué indicador se mide el objetivo y de qué valor guardado salió cada meta (ESC-POL-04). */
    public function targetSources(string $id): JsonResponse
    {
        if (! in_array('pol.objective_targets.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve las metas de los objetivos.');
        }
        $rows = DB::select(
            "select t.id, coalesce(t.period_label, to_char(t.target_on, 'DD/MM/YYYY'), 'Meta') as period, t.actual_value::float as actual, k.name, k.unit, s.period_end::text as period_end, s.value::float as value, s.numerator::float as numerator, s.denominator::float as denominator, s.population, s.status
               from sst_objectives o join kpi_definitions k on k.id = o.indicator_kpi_id join objective_targets t on t.objective_id = o.id and t.deleted_at is null
               left join kpi_snapshots s on s.id = t.kpi_snapshot_id where o.id = ? and o.deleted_at is null order by t.target_on nulls last, t.created_at", [$id]);

        return response()->json(['data' => $rows]);
    }

    /** GET /pol/policies/{id}/comments — observaciones del Comité SST y revisores sobre una versión de la política. */
    public function comments(string $id): JsonResponse
    {
        if (! in_array('pol.sst_policies.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve la política SST.');
        }
        if (! Str::isUuid($id) || ! DB::selectOne('select 1 as ok from sst_policies where id = ? and deleted_at is null', [$id])) {
            throw ApiProblem::notFound('La política no existe.');
        }
        $me = (string) auth()->id();
        $rows = DB::select(
            'select c.id, c.body, c.author_user_id, c.author_role_code, c.created_at, u.full_name as author_name
               from policy_comments c
               left join users u on u.id = c.author_user_id
              where c.sst_policy_id = ? and c.deleted_at is null
              order by c.created_at asc',
            [$id]
        );
        $roleNames = [
            'committee_member' => 'Comité SST',
            'sst_manager' => 'Jefe SST',
            'management' => 'Gerencia',
            'account_admin' => 'Administrador',
            'consultant' => 'Consultor SST',
        ];

        return response()->json(['data' => array_map(fn ($r) => [
            'id' => $r->id,
            'body' => $r->body,
            'author_name' => $r->author_name ?? 'Usuario',
            'author_role' => $roleNames[$r->author_role_code ?? ''] ?? ($r->author_role_code ?: 'Revisor'),
            'created_at' => $r->created_at,
            'mine' => (string) $r->author_user_id === $me,
        ], $rows)]);
    }

    /** POST /pol/policies/{id}/comments — registra una observación del Comité SST sobre una política en borrador o revisión. */
    public function addComment(Request $request, string $id): JsonResponse
    {
        $perms = Permissions::effective();
        if (! array_intersect(['pol.sst_policies.comment', 'pol.sst_policies.update', 'pol.sst_policies.approve'], $perms)) {
            throw ApiProblem::forbidden('Tu rol no puede registrar observaciones en la política SST.');
        }
        $p = Str::isUuid($id) ? DB::selectOne('select id, company_id, title, status, prepared_by from sst_policies where id = ? and deleted_at is null', [$id]) : null;
        if (! $p) {
            throw ApiProblem::notFound('La política no existe.');
        }
        if (! in_array($p->status, ['draft', 'in_review', 'review_required'], true)) {
            throw new ApiProblem(409, 'conflict', 'Comentarios cerrados', 'Solo se pueden registrar observaciones mientras la política está en borrador o en revisión.');
        }
        $d = $request->validate(['body' => ['required', 'string', 'min:2', 'max:2000']], [], ['body' => 'observación']);
        $body = trim($d['body']);
        if (mb_strlen($body) < 2) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Escribe una observación válida.', ['errors' => ['body' => ['Escribe una observación de al menos 2 caracteres.']]]);
        }
        $ctx = app(CompanyContext::class);
        $uid = (string) auth()->id();
        $row = DB::selectOne(
            'insert into policy_comments (company_id, sst_policy_id, author_user_id, author_role_code, body)
             values (?, ?, ?, ?, ?) returning id, body, author_role_code, created_at',
            [$p->company_id, $p->id, $uid, $ctx->roleCode, $body]
        );
        $author = DB::selectOne('select full_name from users where id = ?', [$uid])?->full_name ?? 'Un revisor';
        Notify::users(
            array_filter([$p->prepared_by, ...Notify::roles(['sst_manager', 'management'])]),
            'pol.comment_added',
            'POL',
            $p->id,
            'Nueva observación en la Política SST',
            "{$author} comentó en «{$p->title}»: ".mb_substr($body, 0, 180),
            '/m/pol?t=sst_policies&open='.$p->id,
            'normal',
            'pol.comment_added:'.$row->id
        );

        return response()->json(['data' => [
            'id' => $row->id,
            'body' => $row->body,
            'author_name' => $author,
            'author_role' => $ctx->roleCode === 'committee_member' ? 'Comité SST' : ($ctx->roleCode ?: 'Revisor'),
            'created_at' => $row->created_at,
            'mine' => true,
        ]], 201);
    }

    public function public(string $company, string $id): JsonResponse
    {
        if (! Str::isUuid($company) || ! Str::isUuid($id)) {
            return response()->json(['data' => ['result' => 'invalid']]);
        }

        return DB::transaction(function () use ($company, $id) {
            \App\Core\Tenancy\DbContext::setCompany($company);
            $p = DB::selectOne(
                "select p.title, p.version_number, p.status, p.effective_on, p.approved_at, c.legal_name, c.ruc
                   from sst_policies p join companies c on c.id = p.company_id where p.id = ? and p.deleted_at is null", [$id]);
            if (! $p) {
                return response()->json(['data' => ['result' => 'invalid']]);
            }

            return response()->json(['data' => ['company' => $p->legal_name, 'ruc' => trim((string) $p->ruc), 'title' => $p->title, 'version_number' => (int) $p->version_number,
                'status' => $p->status, 'effective_on' => $p->effective_on, 'approved_at' => $p->approved_at,
                'result' => in_array($p->status, ['current', 'review_required'], true) ? 'valid' : 'not_current']]);
        });
    }
}
