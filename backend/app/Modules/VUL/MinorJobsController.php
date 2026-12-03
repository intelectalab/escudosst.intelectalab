<?php

namespace App\Modules\VUL;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * M-VUL RN-VUL-03: la empresa marca qué puestos tienen trabajos de la lista oficial de trabajos prohibidos para menores
 * (minor_prohibited_jobs, la mantiene la plataforma). Un menor no se asigna a esos puestos (MinorGuard).
 *  GET    /vul/minor-jobs             lista oficial vigente y puestos marcados
 *  POST   /vul/minor-jobs/marks       {position_id, job_id, notes?}
 *  DELETE /vul/minor-jobs/marks/{id}
 * Ver: quien ve los puestos o las adecuaciones; marcar: quien edita los puestos. Cada cambio queda en la bitácora.
 */
class MinorJobsController extends Controller
{
    public function index(): JsonResponse
    {
        $perms = Permissions::effective();
        if (! array_intersect(['ten.positions.read', 'vul.work_adjustments.read'], $perms)) {
            throw ApiProblem::forbidden('Tu rol no ve los puestos.');
        }

        return response()->json(['data' => [
            'jobs' => DB::select('select id, description, legal_reference, to_confirm from minor_prohibited_jobs where deleted_at is null and is_active order by description'),
            'marks' => DB::select('select m.id, m.position_id, p.name as position, m.job_id, j.description as job, m.notes
                                     from position_minor_prohibitions m join positions p on p.id = m.position_id join minor_prohibited_jobs j on j.id = m.job_id
                                    where m.deleted_at is null and p.deleted_at is null order by p.name, j.description'),
            'can_edit' => in_array('ten.positions.update', $perms, true),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->canEdit();
        $d = $request->validate([
            'position_id' => ['required', 'uuid'],
            'job_id' => ['required', 'uuid'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['position_id.required' => 'Elige el puesto.', 'job_id.required' => 'Elige el trabajo prohibido.']);
        if (! DB::selectOne("select 1 as ok from positions where id = ? and deleted_at is null and status = 'active'", [$d['position_id']])) {
            $this->fail('position_id', 'Ese puesto no existe o está inactivo.');
        }
        if (! DB::selectOne('select 1 as ok from minor_prohibited_jobs where id = ? and deleted_at is null and is_active', [$d['job_id']])) {
            $this->fail('job_id', 'Ese trabajo no está en la lista oficial vigente.');
        }
        if (DB::selectOne('select 1 as ok from position_minor_prohibitions where position_id = ? and job_id = ? and deleted_at is null', [$d['position_id'], $d['job_id']])) {
            $this->fail('job_id', 'El puesto ya tiene marcado ese trabajo.');
        }
        $ctx = app(CompanyContext::class);
        $id = DB::selectOne('insert into position_minor_prohibitions (company_id, position_id, job_id, notes, created_by, updated_by) values (?, ?, ?, ?, ?, ?) returning id',
            [$ctx->companyId, $d['position_id'], $d['job_id'], $d['notes'] ?? null, (string) auth()->id(), (string) auth()->id()])->id;
        $this->audit('minor_job_marked', $id, ['position_id' => $d['position_id'], 'job_id' => $d['job_id']]);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->canEdit();
        $m = DB::selectOne('select position_id, job_id from position_minor_prohibitions where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('Esa marca no existe.');
        DB::update('update position_minor_prohibitions set deleted_at = now(), updated_by = ? where id = ?', [(string) auth()->id(), $id]);
        $this->audit('minor_job_unmarked', $id, (array) $m);

        return response()->json(['data' => ['id' => $id]]);
    }

    private function canEdit(): void
    {
        if (! in_array('ten.positions.update', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no puede marcar puestos.');
        }
    }

    private function audit(string $action, string $id, array $changes): void
    {
        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
             values (?, ?, ?, 'user', ?, 'VUL', 'position_minor_prohibitions', ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $action, $id, json_encode($changes, JSON_UNESCAPED_UNICODE), request()->ip(), mb_substr((string) request()->userAgent(), 0, 300)]
        );
    }

    private function fail(string $field, string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $message, ['errors' => [$field => [$message]]]);
    }
}
