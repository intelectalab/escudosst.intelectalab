<?php

namespace App\Modules\REC;

use App\Core\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Captura rápida de una observación de conducta (SCR-OBS-01) con sus comportamientos. La usan la pantalla en línea
 * (POST /obs/observe) y la sincronización sin señal (OBS-03): mismas validaciones, mismo resultado.
 */
final class BehaviorObservations
{
    public const CATEGORIES = ['ppe', 'body_position', 'tools', 'procedures', 'housekeeping', 'communication', 'other'];

    /** @return array<string, mixed> Datos validados */
    public static function validate(array $input): array
    {
        $d = Validator::make($input, [
            'site_id' => ['required', 'uuid'],
            'area_id' => ['nullable', 'uuid'],
            'task_observed' => ['nullable', 'string', 'max:300'],
            'observed_worker_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'feedback_given' => ['required', 'boolean'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'observed_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.category' => ['required', 'in:'.implode(',', self::CATEGORIES)],
            'items.*.behavior' => ['required', 'string', 'max:300'],
            'items.*.result' => ['required', 'in:safe,at_risk,not_observed'],
        ], ['site_id.required' => 'Elige la sede.', 'feedback_given.required' => 'Indica si diste retroalimentación.',
            'observed_on.before_or_equal' => 'La fecha de la observación no puede ser futura.'])->validate();
        if (! array_filter($d['items'], fn ($i) => $i['result'] !== 'not_observed')) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Marca al menos un comportamiento como seguro o en riesgo.', ['errors' => ['items' => ['Marca al menos un comportamiento como seguro o en riesgo.']]]);
        }

        return $d;
    }

    /** Crea la observación enviada con sus comportamientos (sin «no observado») y devuelve su id. Va dentro de una transacción. */
    public static function create(RecordsService $records, array $d): string
    {
        $list = DB::selectOne("select id from behavior_lists where status = 'current' and deleted_at is null")?->id;
        $resObs = Registry::resource('OBS', 'behavior_observations');
        $resItem = Registry::resource('OBS', 'behavior_observation_items');
        $o = $records->create($resObs, array_filter([
            'observed_on' => $d['observed_on'] ?? now('America/Lima')->format('Y-m-d'), 'observer_user_id' => (string) auth()->id(), 'site_id' => $d['site_id'],
            'area_id' => $d['area_id'] ?? null, 'task_observed' => $d['task_observed'] ?? null, 'observed_worker_count' => $d['observed_worker_count'] ?? null,
            'feedback_given' => $d['feedback_given'], 'comments' => $d['comments'] ?? null,
        ], fn ($x) => $x !== null));
        // RN-OBS-05: la observación guarda la versión de la lista con que se hizo (la pone el sistema).
        DB::update('update behavior_observations set behavior_list_id = ? where id = ?', [$list, $o['id']]);
        foreach ($d['items'] as $i) {
            if ($i['result'] !== 'not_observed') {
                $records->create($resItem, ['observation_id' => $o['id'], 'category' => $i['category'], 'behavior' => $i['behavior'], 'result' => $i['result']]);
            }
        }
        $records->update($resObs, $o['id'], ['status' => 'submitted']);

        return $o['id'];
    }
}
