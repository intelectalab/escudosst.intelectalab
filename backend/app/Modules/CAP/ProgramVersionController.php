<?php

namespace App\Modules\CAP;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M-PCA RN-PCA-06 / criterio 4: el programa de capacitación aprobado no se modifica; se crea una nueva versión en borrador con
 * sus temas (los temas ya capacitados conservan su capacitación). Al aprobarse la nueva versión, la anterior queda cerrada.
 */
final class ProgramVersionController
{
    public function __invoke(string $id): JsonResponse
    {
        if (! in_array('pca.training_programs.create', Permissions::effective(), true)) {
            RoleHint::remember('pca.training_programs.create');
            throw ApiProblem::forbidden('Tu rol no crea versiones del programa de capacitación.');
        }
        $p = Str::isUuid($id) ? DB::selectOne('select * from training_programs where id = ? and deleted_at is null', [$id]) : null;
        if (! $p) {
            throw ApiProblem::notFound('El programa no existe o es de otra empresa.');
        }
        if (! in_array($p->status, ['approved', 'in_execution'], true)) {
            throw new ApiProblem(409, 'conflict', 'Programa no aprobado', 'Mientras está en borrador, el programa se cambia directamente.');
        }
        if (DB::selectOne("select 1 as ok from training_programs where year = ? and deleted_at is null and status in ('draft', 'committee_review')", [$p->year])) {
            throw new ApiProblem(409, 'conflict', 'Ya hay una versión en trámite', 'Ya existe una versión de ese año en borrador o en revisión del comité.');
        }
        $uid = (string) auth()->id();

        return DB::transaction(function () use ($p, $uid) {
            $v = (int) DB::selectOne('select coalesce(max(version_number), 0) + 1 as n from training_programs where year = ? and deleted_at is null', [$p->year])->n;
            $new = DB::selectOne(
                "insert into training_programs (company_id, year, title, annual_program_id, status, min_trainings_param, notes, version_number, previous_program_id, created_by, updated_by)
                 values (?, ?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?) returning id",
                [$p->company_id, $p->year, $p->title, $p->annual_program_id, $p->min_trainings_param, $p->notes, $v, $p->id, $uid, $uid])->id;
            DB::insert(
                'insert into training_program_items (company_id, training_program_id, topic, training_type, is_mandatory_legal, legal_basis, target_audience, position_id,
                        planned_month, duration_minutes, modality, provider, responsible_user_id, training_id, status, reschedule_reason, original_month, target_positions, during_working_hours,
                        created_by, updated_by)
                 select company_id, ?, topic, training_type, is_mandatory_legal, legal_basis, target_audience, position_id, planned_month, duration_minutes, modality, provider,
                        responsible_user_id, training_id, status, reschedule_reason, original_month, target_positions, during_working_hours, ?, ?
                   from training_program_items where training_program_id = ? and deleted_at is null', [$new, $uid, $uid, $p->id]);

            return response()->json(['data' => ['id' => $new, 'version_number' => $v]], 201);
        });
    }
}
