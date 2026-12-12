<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\Rules\FieldOpsRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * EQE-03 (SCR-EQE-03 «Contenido … reposición»): consumos y reposiciones de los ítems del botiquín.
 *  GET  /eqe/kits/{kit}/movements          historial del botiquín (más recientes primero)
 *  POST /eqe/kit-items/{item}/movements    {movement_type: consumption|replenishment, quantity, reason?, expires_on?, lot?}
 * El movimiento cambia la cantidad actual del ítem y recalcula el estado del botiquín (RN-EQE-04). En una reposición se puede
 * anotar el nuevo vencimiento y lote.
 */
class KitMovementsController extends Controller
{
    public function index(string $kit): JsonResponse
    {
        $this->can('eqe.first_aid_kit_items.read');
        if (! Str::isUuid($kit) || ! DB::selectOne('select 1 as ok from first_aid_kits where id = ? and deleted_at is null', [$kit])) {
            throw ApiProblem::notFound('El botiquín no existe.');
        }
        $rows = DB::select(
            'select m.id, m.item_id, i.item_name, i.unit, m.movement_type, m.quantity, m.quantity_after, m.reason, m.expires_on, m.lot, m.moved_at, u.full_name as moved_by
               from first_aid_kit_movements m join first_aid_kit_items i on i.id = m.item_id left join users u on u.id = m.created_by
              where m.kit_id = ? order by m.moved_at desc, m.id desc limit 300', [$kit]);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, string $item): JsonResponse
    {
        $this->can('eqe.first_aid_kit_items.update');
        $d = $request->validate([
            'movement_type' => ['required', 'in:consumption,replenishment'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:300'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'lot' => ['nullable', 'string', 'max:60'],
        ], ['quantity.gt' => 'La cantidad debe ser mayor que cero.', 'movement_type.in' => 'Elige consumo o reposición.']);
        $i = Str::isUuid($item) ? DB::selectOne('select id, kit_id, current_quantity from first_aid_kit_items where id = ? and deleted_at is null for update', [$item]) : null;
        if (! $i) {
            throw ApiProblem::notFound('Ese ítem no está en el botiquín.');
        }
        $qty = (float) $d['quantity'];
        $now = (float) ($i->current_quantity ?? 0);
        if ($d['movement_type'] === 'consumption' && $qty > $now) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', "Solo quedan {$now} en el botiquín.", ['errors' => ['quantity' => ["Solo quedan {$now} en el botiquín."]]]);
        }
        if ($d['movement_type'] === 'consumption' && empty(trim((string) ($d['reason'] ?? '')))) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Indica para qué se usó (por ejemplo, la atención o el área).', ['errors' => ['reason' => ['Indica para qué se usó.']]]);
        }
        $after = $d['movement_type'] === 'consumption' ? $now - $qty : $now + $qty;
        $uid = (string) auth()->id();
        $id = DB::transaction(function () use ($i, $d, $qty, $after, $uid) {
            $id = DB::selectOne(
                'insert into first_aid_kit_movements (company_id, kit_id, item_id, movement_type, quantity, quantity_after, reason, expires_on, lot, created_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) returning id',
                [app(CompanyContext::class)->companyId, $i->kit_id, $i->id, $d['movement_type'], $qty, $after, $d['reason'] ?? null,
                    $d['expires_on'] ?? null, $d['lot'] ?? null, $uid])->id;
            // La reposición puede traer otro vencimiento y lote: el ítem queda con los del producto repuesto.
            $set = ['current_quantity = ?'];
            $bind = [$after];
            if ($d['movement_type'] === 'replenishment' && ! empty($d['expires_on'])) {
                $set[] = 'expires_on = ?';
                $bind[] = $d['expires_on'];
            }
            if ($d['movement_type'] === 'replenishment' && ! empty($d['lot'])) {
                $set[] = 'lot = ?';
                $bind[] = $d['lot'];
            }
            DB::update('update first_aid_kit_items set '.implode(', ', $set).', updated_by = ?, updated_at = now() where id = ?', [...$bind, $uid, $i->id]);
            FieldOpsRules::refreshKit($i->kit_id);

            return $id;
        });

        return response()->json(['data' => ['id' => $id, 'quantity_after' => $after,
            'kit_status' => DB::selectOne('select status from first_aid_kits where id = ?', [$i->kit_id])->status]], 201);
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede hacer esto con el botiquín.');
        }
    }
}
