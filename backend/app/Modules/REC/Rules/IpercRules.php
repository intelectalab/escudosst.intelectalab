<?php

namespace App\Modules\REC\Rules;

use App\Modules\IPC\Services\RiskEvaluator;
use App\Modules\IPC\Services\UvRadiation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * IPC · Matriz IPERC (docs/modulos/M-IPC.md §8).
 * - Al crear una matriz se abre su versión 1 en borrador.
 * - Solo se editan filas y controles de una versión en borrador (RN-IPC-06): una versión aprobada queda congelada.
 * - Cada fila se evalúa con los criterios de la matriz: probabilidad, puntaje, nivel y si es significativo (RN-IPC-01, 02).
 * - El riesgo residual usa los mismos criterios y no supera al inicial (RN-IPC-04).
 * - Las versiones nuevas y los cambios de estado se hacen con el flujo de la matriz, no editando la versión.
 */
class IpercRules extends RecordRules
{
    public function __construct(private RiskEvaluator $eval) {}

    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        match ($res['table']) {
            'iperc_matrices' => $this->matrix($values, $current),
            'iperc_versions' => $this->version($op, $current),
            'iperc_rows' => $this->row($values, $current, $extra),
            'iperc_controls' => $this->control($values, $current),
            'risk_criteria' => $this->criteria($values, $current),
            default => null,
        };
    }

    /**
     * SCR-IPC-02 / RN-IPC-01/02: las bandas de nivel no se cruzan ni dejan huecos, cada una tiene nombre y color (verde, ámbar o rojo),
     * la escala de severidad tiene valores distintos y el nivel desde el que un riesgo es significativo es una de las bandas.
     */
    private function criteria(array &$values, ?object $current): void
    {
        $dec = function ($v) {
            for ($i = 0; $i < 2 && is_string($v); $i++) {
                $v = json_decode($v, true);
            }

            return is_array($v) ? $v : [];
        };
        if (array_key_exists('level_bands', $values)) {
            $bands = $dec($values['level_bands']);
            if ($bands === []) {
                $this->fail('level_bands', 'Define al menos una banda de nivel de riesgo.');
            }
            usort($bands, fn ($a, $b) => (float) ($a['min'] ?? 0) <=> (float) ($b['min'] ?? 0));
            $prev = null;
            foreach ($bands as $i => $b) {
                if (! trim((string) ($b['label'] ?? '')) || ! isset($b['min'], $b['max']) || ! is_numeric($b['min']) || ! is_numeric($b['max'])) {
                    $this->fail('level_bands', 'Cada banda necesita su nombre y su rango (desde y hasta).');
                }
                if ((float) $b['min'] > (float) $b['max']) {
                    $this->fail('level_bands', "En la banda «{$b['label']}» el «desde» es mayor que el «hasta».");
                }
                if (! in_array($b['color'] ?? null, ['green', 'amber', 'red'], true)) {
                    $this->fail('level_bands', "Elige el color de la banda «{$b['label']}» (verde, ámbar o rojo).");
                }
                if ($prev !== null && (float) $b['min'] <= (float) $prev['max']) {
                    $this->fail('level_bands', "Las bandas «{$prev['label']}» y «{$b['label']}» se cruzan.");
                }
                $bands[$i]['code'] = trim((string) ($b['code'] ?? '')) ?: Str::slug($b['label'], '_');
                $prev = $b;
            }
            if (count(array_unique(array_column($bands, 'code'))) !== count($bands)) {
                $this->fail('level_bands', 'Dos bandas tienen el mismo nombre.');
            }
            $values['level_bands'] = array_values($bands);
        }
        if (array_key_exists('severity_scale', $values)) {
            $scale = $dec($values['severity_scale']);
            $vals = array_map(fn ($x) => $x['value'] ?? null, $scale);
            if ($scale === [] || in_array(null, $vals, true) || count(array_unique($vals)) !== count($vals)) {
                $this->fail('severity_scale', 'La escala de severidad necesita valores distintos, cada uno con su descripción.');
            }
        }
        $bands = $dec($this->value($values, $current, 'level_bands'));
        $sig = $this->value($values, $current, 'significant_from_level');
        if ($sig && $bands && ! in_array($sig, array_column($bands, 'code'), true)) {
            $this->fail('significant_from_level', 'El nivel significativo debe ser una de las bandas definidas.');
        }
    }

    public function after(string $op, array $res, string $id, array $values, ?object $current): void
    {
        if ($res['table'] === 'iperc_rows') {
            // D.S. 003-2026-SA: con exposición alta a la radiación solar, la rotación aparece como control exigible.
            UvRadiation::syncRotation($id);
        }
        if ($res['table'] !== 'iperc_matrices') {
            return;
        }
        if ($op === 'create') {
            $m = DB::selectOne('select company_id from iperc_matrices where id = ?', [$id]);
            DB::insert(
                "insert into iperc_versions (company_id, iperc_matrix_id, version_number, status, change_reason, created_by, updated_by)
                 values (?, ?, 1, 'draft', 'Elaboración inicial', ?, ?)",
                [$m->company_id, $id, (string) auth()->id(), (string) auth()->id()]
            );
        } elseif (array_key_exists('risk_criteria_id', $values) && $values['risk_criteria_id'] !== $current->risk_criteria_id) {
            $this->reevaluateDraft($id, $values['risk_criteria_id']);
        }
    }

    public function prepareDelete(array $res, object $current): void
    {
        if ($res['table'] === 'iperc_versions') {
            if ($current->status !== 'draft') {
                $this->invalidTransition('Solo se puede eliminar una versión en borrador.');
            }
            if ((int) DB::selectOne('select count(*) as n from iperc_versions where iperc_matrix_id = ? and deleted_at is null', [$current->iperc_matrix_id])->n === 1) {
                $this->conflict('Es la única versión de la matriz. Archiva la matriz si ya no se usa.');
            }
        }
        if ($res['table'] === 'iperc_rows') {
            $this->draftVersion($current->iperc_version_id);
        }
        if ($res['table'] === 'iperc_controls') {
            $this->draftVersion($this->rowVersion($current->iperc_row_id));
            if ($current->requirement_key === UvRadiation::ROTATION
                && UvRadiation::rotationRequired(DB::selectOne('select uv_exposure_level from iperc_rows where id = ?', [$current->iperc_row_id])?->uv_exposure_level)) {
                $this->invalidTransition('La rotación periódica es exigible con exposición alta a la radiación solar (D.S. 003-2026-SA): no se elimina.');
            }
        }
    }

    private function matrix(array &$values, ?object $current): void
    {
        $criteria = $this->value($values, $current, 'risk_criteria_id');
        if ($criteria && ! DB::selectOne("select 1 as ok from risk_criteria where id = ? and status = 'active' and deleted_at is null", [$criteria])) {
            $this->fail('risk_criteria_id', 'Elige criterios de evaluación activos.');
        }
        $site = $this->value($values, $current, 'site_id');
        $area = $this->value($values, $current, 'area_id');
        if ($area && $site && ! DB::selectOne('select 1 as ok from areas where id = ? and site_id = ?', [$area, $site])) {
            $this->fail('area_id', 'El área elegida no pertenece a esa sede.');
        }
        if ($current && array_key_exists('risk_criteria_id', $values) && $values['risk_criteria_id'] !== $current->risk_criteria_id
            && ! DB::selectOne("select 1 as ok from iperc_versions where iperc_matrix_id = ? and status = 'draft' and deleted_at is null", [$current->id])) {
            $this->fail('risk_criteria_id', 'Los criterios solo cambian para una versión nueva: abre una nueva versión primero (las aprobadas no se recalculan).');
        }
    }

    private function version(string $op, ?object $current): void
    {
        if ($op === 'create') {
            $this->conflict('Las versiones se crean desde la matriz con «Nueva versión».');
        }
        if ($current && $current->status !== 'draft') {
            $this->invalidTransition('La versión ya no está en borrador: no se puede editar.');
        }
    }

    private function row(array &$values, ?object $current, array &$extra): void
    {
        $versionId = $this->value($values, $current, 'iperc_version_id');
        if ($current && array_key_exists('iperc_version_id', $values) && $values['iperc_version_id'] !== $current->iperc_version_id) {
            $this->fail('iperc_version_id', 'Una fila no se mueve a otra versión.');
        }
        $version = $this->draftVersion($versionId);
        $c = $this->eval->criteria($version->risk_criteria_id);

        // Peligro del catálogo: completa peligro, riesgo y consecuencia si vienen vacíos.
        $hazardId = $this->value($values, $current, 'hazard_catalog_id');
        if ($hazardId && (! $this->value($values, $current, 'hazard') || ! $this->value($values, $current, 'risk'))) {
            $h = DB::selectOne('select hazard, risk, possible_consequence from hazard_catalog where id = ?', [$hazardId]);
            $values['hazard'] = $this->value($values, $current, 'hazard') ?: $h->hazard;
            $values['risk'] = $this->value($values, $current, 'risk') ?: $h->risk;
            if (! $this->value($values, $current, 'consequence') && $h->possible_consequence) {
                $values['consequence'] = $h->possible_consequence;
            }
        }
        foreach (['hazard' => 'Completa el peligro (o elígelo del catálogo).', 'risk' => 'Completa el riesgo (o elige el peligro del catálogo).'] as $f => $msg) {
            if (! $this->value($values, $current, $f)) {
                $this->fail($f, $msg);
            }
        }

        // El nivel de exposición es solo del peligro «Radiación solar UV» del catálogo base; al enviar la matriz es obligatorio.
        if ($hazardId !== UvRadiation::hazardId() && $this->value($values, $current, 'uv_exposure_level')) {
            $values['uv_exposure_level'] = null;
        }

        $detail = $this->value($values, $current, 'probability_detail');
        if (is_string($detail)) {
            $detail = json_decode($detail, true);
        }
        $prob = $this->value($values, $current, 'probability_value');
        $ev = $this->eval->evaluate($c, $prob === null ? null : (int) $prob, $detail, ($s = $this->value($values, $current, 'severity_value')) === null ? null : (int) $s);
        $values['probability_value'] = $ev['probability'];
        $values['severity_value'] = $ev['severity'];
        if ($c['method'] === 'pxs_index') {
            $values['probability_detail'] = $ev['detail'];
        }
        $extra['risk_level'] = ['?', [$ev['level']]];
        $extra['is_significant'] = ['?::boolean', [$ev['significant'] ? 'true' : 'false']];

        $rp = $this->value($values, $current, 'residual_probability');
        $rs = $this->value($values, $current, 'residual_severity');
        if (($rp === null) !== ($rs === null)) {
            $this->fail($rp === null ? 'residual_probability' : 'residual_severity', 'Para el riesgo residual indica probabilidad y severidad.');
        }
        $extra['residual_level'] = $rp === null ? ['null', []] : ['?', [$this->eval->residual($c, (int) $rp, (int) $rs, $ev['score'])['level']]];

        $position = $this->value($values, $current, 'position_id');
        if ($position && ! DB::selectOne("select 1 as ok from positions where id = ? and status = 'active' and deleted_at is null", [$position])) {
            $this->fail('position_id', 'El puesto no está activo.');
        }
        if ($current === null) {
            $this->lockSeries('iperc_rows:'.$versionId);
            $next = (int) DB::selectOne('select coalesce(max(row_number), 0) + 1 as n from iperc_rows where iperc_version_id = ? and deleted_at is null', [$versionId])->n;
            $extra['row_number'] = ['?', [$next]];
        }
    }

    private function control(array &$values, ?object $current): void
    {
        $rowId = $this->value($values, $current, 'iperc_row_id');
        if ($current && array_key_exists('iperc_row_id', $values) && $values['iperc_row_id'] !== $current->iperc_row_id) {
            $this->fail('iperc_row_id', 'Un control no se mueve a otra fila.');
        }
        $status = DB::selectOne('select v.status from iperc_rows r join iperc_versions v on v.id = r.iperc_version_id where r.id = ?', [$rowId])?->status;
        // En una versión aprobada solo se sigue la implementación (estado, responsable, fecha); lo demás queda congelado.
        $frozen = array_intersect(array_keys($values), ['hierarchy', 'description', 'is_existing', 'iperc_row_id', 'ppe_item_id', 'procedure_id', 'training_id']);
        if ($status !== 'draft' && ($current === null || $frozen !== [])) {
            $this->invalidTransition('La versión ya fue enviada o aprobada: el control no se puede cambiar. Abre una nueva versión de la matriz.');
        }
        // SCR-IPC-04 / RN-IPC-10: vínculos del control a EPP, PETS y capacitación (la empresa y la existencia ya se validan como referencia).
        $ppe = $this->value($values, $current, 'ppe_item_id');
        if ($ppe && $this->value($values, $current, 'hierarchy') !== 'ppe') {
            $this->fail('ppe_item_id', 'Solo un control de EPP se vincula a un ítem de EPP.');
        }
        if (($values['ppe_item_id'] ?? null) && ! DB::selectOne('select 1 as ok from ppe_items where id = ? and is_active and deleted_at is null', [$values['ppe_item_id']])) {
            $this->fail('ppe_item_id', 'El EPP elegido está inactivo: elige uno vigente del catálogo.');
        }
        if (($values['procedure_id'] ?? null) && ! DB::selectOne("select 1 as ok from procedures where id = ? and status = 'active' and deleted_at is null", [$values['procedure_id']])) {
            $this->fail('procedure_id', 'El PETS elegido está archivado: elige uno activo.');
        }
        if (($values['training_id'] ?? null) && ! DB::selectOne("select 1 as ok from trainings where id = ? and status <> 'cancelled' and deleted_at is null", [$values['training_id']])) {
            $this->fail('training_id', 'La capacitación elegida está anulada: elige otra.');
        }
        if (($values['is_existing'] ?? false) === true && ! array_key_exists('status', $values) && $current === null) {
            $values['status'] = 'existing';
        }
        // M-IPC §9: propuesto → en implementación → implementado → verificado; un control propuesto se puede rechazar.
        $to = $values['status'] ?? null;
        if ($to !== null && $to !== $current?->status) {
            if ($to === 'rejected' && $current?->status !== 'proposed') {
                $this->fail('status', 'Solo se rechaza un control propuesto.');
            }
            if ($to === 'in_progress' && ! in_array($current?->status, ['proposed', 'implemented'], true)) {
                $this->fail('status', 'Un control pasa a «En implementación» desde «Propuesto».');
            }
            if (in_array($current?->status, ['rejected', 'cancelled'], true)) {
                $this->fail('status', 'El control está rechazado o cancelado: registra uno nuevo.');
            }
        }
    }

    private function draftVersion(string $versionId): object
    {
        $v = DB::selectOne('select v.id, v.status, m.risk_criteria_id from iperc_versions v join iperc_matrices m on m.id = v.iperc_matrix_id
                             where v.id = ? and v.deleted_at is null', [$versionId]);
        if (! $v) {
            $this->fail('iperc_version_id', 'La versión no existe.');
        }
        if ($v->status !== 'draft') {
            $this->invalidTransition('Esta versión ya fue enviada o aprobada y quedó congelada. Para cambiarla, abre una nueva versión de la matriz.');
        }

        return $v;
    }

    private function rowVersion(string $rowId): string
    {
        return DB::selectOne('select iperc_version_id from iperc_rows where id = ?', [$rowId])->iperc_version_id;
    }

    /** Al cambiar los criterios de una matriz, se recalculan solo las filas del borrador (RN-IPC-11). */
    private function reevaluateDraft(string $matrixId, string $criteriaId): void
    {
        $c = $this->eval->criteria($criteriaId);
        $rows = DB::select("select r.* from iperc_rows r join iperc_versions v on v.id = r.iperc_version_id
                             where v.iperc_matrix_id = ? and v.status = 'draft' and r.deleted_at is null", [$matrixId]);
        foreach ($rows as $r) {
            try {
                $ev = $this->eval->evaluate($c, (int) $r->probability_value, json_decode((string) $r->probability_detail, true), (int) $r->severity_value);
                $level = $ev['level'];
                $sig = $ev['significant'];
            } catch (\Throwable $e) {
                // La escala cambió y la fila ya no encaja: queda marcada para revisar con el nivel más alto (y en el registro técnico).
                Log::warning('iperc_reevaluate_row', ['row' => $r->id, 'criteria' => $criteriaId, 'error' => $e->getMessage()]);
                $codes = array_column($c['bands'], 'code');
                $level = end($codes);
                $sig = true;
            }
            DB::update('update iperc_rows set risk_level = ?, is_significant = ?, residual_probability = null, residual_severity = null, residual_level = null where id = ?',
                [$level, $sig ? 'true' : 'false', $r->id]);
        }
    }
}
