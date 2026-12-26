<?php

namespace App\Modules\REC\Rules;

use App\Core\Auth\Permissions;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Reglas de objetivos SST y brechas de la línea base según sus fichas:
 * - M-POL RN-POL-05: el objetivo se liga a la política vigente y, para activarse, tiene al menos una meta con valor, unidad y periodo.
 * - M-LBA §9: una brecha aceptada como riesgo la acepta la gerencia con su motivo; cerrada exige su acción verificada o el motivo.
 */
class PlanningRules extends RecordRules
{
    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        match ($res['table']) {
            'sst_objectives' => $this->objective($op, $values, $current),
            'baseline_gaps' => $this->gap($values, $current),
            default => null,
        };
    }

    private function objective(string $op, array &$values, ?object $current): void
    {
        if ($op === 'create' && ! isset($values['policy_id'])) {
            $values['policy_id'] = DB::selectOne("select id from sst_policies where status = 'current' and deleted_at is null order by approved_at desc nulls last limit 1")?->id;
        }
        $policy = $this->value($values, $current, 'policy_id');
        if (! $policy) {
            $this->fail('policy_id', 'Liga el objetivo a la política SST vigente (aprueba primero la política).');
        }
        if (array_key_exists('policy_id', $values) && DB::selectOne('select status from sst_policies where id = ?', [$policy])?->status !== 'current') {
            $this->fail('policy_id', 'El objetivo se liga a la política vigente, no a un borrador ni a una versión anterior.');
        }
        // El objetivo se mide con un indicador del tablero o con uno redactado; nunca sin ninguno (ESC-POL-04).
        if (($op === 'create' || array_intersect(['indicator', 'indicator_kpi_id'], array_keys($values)))
            && ! $this->value($values, $current, 'indicator_kpi_id') && ! trim((string) $this->value($values, $current, 'indicator'))) {
            $this->fail('indicator', 'Elige el indicador del tablero que mide este objetivo o, si no hay uno, escribe cómo se medirá.');
        }
        // M-POL §9: draft → approved (gerencia, pol.sst_objectives.approve) → active («En curso»). Quien solo aprueba no edita el objetivo.
        $to = $values['status'] ?? null;
        $from = $current?->status;
        if ($op === 'update' && ! in_array('pol.sst_objectives.update', Permissions::effective(), true)
            && (array_diff(array_keys($values), ['status']) || ! in_array($to, ['approved', 'draft'], true) || $from !== 'draft' && $to !== 'draft')) {
            $this->fail('status', 'Tu rol solo aprueba el objetivo o lo devuelve a borrador; los datos los edita el área de SST.');
        }
        if ($to === 'active' && $from !== 'active' && ! in_array($from, ['approved', 'achieved', 'not_achieved'], true)) {
            $this->fail('status', 'El objetivo pasa a «En curso» después de que la gerencia lo aprueba.');
        }
        if ($to === 'approved' && $from !== 'approved' && $from !== 'draft' && $from !== null) {
            $this->fail('status', 'Solo se aprueba un objetivo en borrador.');
        }
        // RN-POL-05: para activarse, el objetivo tiene al menos una meta (pestaña «Metas») con valor, unidad y periodo.
        if ($to === 'active' && ! DB::selectOne("select 1 as ok from objective_targets where objective_id = ? and deleted_at is null and target_value is not null
                                                  and trim(coalesce(unit, '')) <> '' and (trim(coalesce(period_label, '')) <> '' or target_on is not null)", [$current?->id])) {
            $this->fail('status', 'Para activar el objetivo registra al menos una meta con valor, unidad y periodo (pestaña «Metas»).');
        }
    }

    private function gap(array &$values, ?object $current): void
    {
        $to = $values['status'] ?? null;
        if ($to === 'accepted_risk' && ($current?->status !== 'accepted_risk')) {
            $role = app(CompanyContext::class)->roleCode;
            if (! in_array($role, ['management', 'account_admin'], true)) {
                $this->fail('status', 'Aceptar una brecha como riesgo lo decide la gerencia.');
            }
            if (! trim((string) $this->value($values, $current, 'proposed_action'))) {
                $this->fail('proposed_action', 'Explica por qué se acepta el riesgo y cómo se controla mientras tanto.');
            }
        }
        if ($to === 'closed' && $current && $current->status !== 'closed') {
            $action = $this->value($values, $current, 'corrective_action_id');
            if (! $action || ! in_array(DB::selectOne('select status from corrective_actions where id = ?', [$action])?->status, ['verified', 'closed'], true)) {
                $this->fail('status', 'La brecha se cierra cuando su acción correctiva está verificada.');
            }
            $values['closed_at'] = now()->toIso8601String();
        }
    }
}
