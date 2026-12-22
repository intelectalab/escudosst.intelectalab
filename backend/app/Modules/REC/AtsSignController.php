<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Contracts\SignatureProvider;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M-ATS SCR-ATS-03 «Firmas del equipo»: firma asistida uno tras otro en la pantalla del líder (M-FIR RN-FIR-05). Cada trabajador
 * firma con su trazo o se identifica con su DNI y PIN; quien asiste queda como testigo. La firma del supervisor va al final
 * (el ATS pasa a «firmado»). Decisión 22/12: el trabajador de un contratista también firma aquí, con su número de documento y su
 * trazo (no tiene app ni PIN); ya no se anota a mano desde el registro genérico.
 *
 *  GET  /ats/forms/{id}/participants         participantes con su rol y si ya firmaron
 *  POST /ats/participants/{id}/sign          firma asistida del participante: {assisted, dni + pin | image}; contratista: {assisted, dni, image}
 */
class AtsSignController
{
    private const ROLES = ['leader' => 'Líder', 'executor' => 'Ejecutor', 'supervisor' => 'Supervisor', 'watcher' => 'Vigía'];

    public function participants(string $id): JsonResponse
    {
        $this->can('ats.ats_participants.read');
        $form = DB::selectOne('select id, status from ats_forms where id = ? and deleted_at is null', [$id]);
        if (! $form) {
            throw ApiProblem::notFound('El ATS no existe.');
        }
        $rows = DB::select(
            "select p.id, p.worker_id, p.contractor_worker_id, p.role, p.signed_at, p.late_signature, coalesce(w.full_name, concat_ws(' ', cw.first_name, cw.paternal_last_name)) as full_name
               from ats_participants p left join workers w on w.id = p.worker_id left join contractor_workers cw on cw.id = p.contractor_worker_id
              where p.ats_form_id = ? and p.deleted_at is null
              order by case p.role when 'leader' then 0 when 'executor' then 1 when 'watcher' then 2 else 3 end, p.created_at", [$id]);

        return response()->json(['data' => [
            'status' => $form->status,
            'participants' => array_map(fn ($r) => [
                'id' => $r->id, 'full_name' => $r->full_name, 'role' => $r->role, 'role_label' => self::ROLES[$r->role] ?? $r->role,
                'signed' => $r->signed_at !== null, 'late_signature' => (bool) $r->late_signature,
                // Todos firman con la firma asistida; el de contratista con su documento y su trazo (sin PIN).
                'assisted' => true, 'contractor' => $r->contractor_worker_id !== null,
            ], $rows),
        ]]);
    }

    public function sign(Request $request, string $id): JsonResponse
    {
        $this->can('ats.ats_participants.update');
        $p = Str::isUuid($id) ? DB::selectOne(
            'select p.id, p.worker_id, p.contractor_worker_id, p.ats_form_id, p.signed_at, f.status as form_status from ats_participants p join ats_forms f on f.id = p.ats_form_id
              where p.id = ? and p.deleted_at is null and f.deleted_at is null for update of p', [$id]) : null;
        if (! $p) {
            throw ApiProblem::notFound('El participante no existe.');
        }
        if ($p->signed_at) {
            throw new ApiProblem(409, 'conflict', 'Ya firmó', 'Este participante ya firmó el ATS.');
        }
        if (in_array($p->form_status, ['closed', 'cancelled'], true)) {
            throw new ApiProblem(409, 'invalid_transition', 'ATS cerrado', 'El ATS está cerrado: no se modifica.');
        }
        // RN-ATS-03: con ats_block_untrained activo, quien no tiene la capacitación exigida no firma (igual que desde su app).
        // Las capacitaciones son de los trabajadores de la empresa (AtsTrainingController): al contratista no se le aplica.
        if ($p->worker_id && LegalParams::flag('ats_block_untrained', false)
            && ($miss = AtsTrainingController::missing((string) $p->ats_form_id, (string) $p->worker_id))) {
            throw new ApiProblem(409, 'conflict', 'Falta capacitación', 'Este trabajador no puede firmar el ATS: le falta la capacitación «'.implode('», «', $miss).'».');
        }

        $sig = DB::transaction(function () use ($request, $p) {
            $sig = $p->worker_id
                ? app(SignatureProvider::class)->signAssisted($request, 'ats_participants', $p->id, $p->worker_id, 'worker')
                : app(SignatureProvider::class)->signAssistedContractor($request, 'ats_participants', $p->id, $p->contractor_worker_id, 'worker');
            // RN-ATS-02: si el ATS ya estaba firmado o en ejecución, o ya pasó la hora de inicio, queda como firma tardía.
            DB::update("update ats_participants p set signature_id = ?, signed_at = now(), updated_by = ?, updated_at = now(),
                    late_signature = exists (select 1 from ats_forms f where f.id = p.ats_form_id and (f.status in ('signed_by_team', 'active') or f.started_at < now()))
                  where p.id = ?", [$sig, (string) auth()->id(), $p->id]);

            return $sig;
        });

        return response()->json(['data' => ['signature_id' => $sig]], 201);
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede hacer esto con las firmas del ATS.');
        }
    }
}
