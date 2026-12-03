<?php

namespace App\Modules\MAP;

use App\Http\Controllers\Controller;
use App\Modules\REC\Rules\DocsFieldRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Mapa de riesgos (M-MAP):
 *  GET /map/overview          SCR-MAP-01: mapas por sede y piso (sin los obsoletos) con su plano para la miniatura y el
 *                             semáforo de coherencia con el IPERC (SCR-MAP-03): rojo si hay riesgos significativos sin
 *                             pictograma ni justificación (RN-MAP-02), ámbar si hay pictogramas ligados a filas retiradas o
 *                             el mapa requiere revisión por cambio de IPERC (RN-MAP-03), verde si está coherente.
 *  GET /map/current?site_id=  mapa vigente de la sede, para abrirlo desde inducciones (CAP) y simulacros (SIM) (M-MAP §11).
 */
class OverviewController extends Controller
{
    public function overview(): JsonResponse
    {
        $maps = DB::select(
            "select m.id, m.title, m.floor_label, m.version_number, m.status, m.plan_file_id, m.site_id, s.name as site_name, a.name as area_name, f.mime_type as plan_mime,
                    (select count(*) from risk_map_markers k join iperc_rows r on r.id = k.iperc_row_id left join iperc_versions v on v.id = r.iperc_version_id
                      where k.risk_map_id = m.id and k.deleted_at is null and (r.deleted_at is not null or v.status = 'obsolete'))::int as stale
               from risk_maps m join sites s on s.id = m.site_id left join areas a on a.id = m.area_id left join files f on f.id = m.plan_file_id
              where m.deleted_at is null and m.status <> 'superseded'
              order by s.name, m.floor_label nulls first, m.version_number desc");

        return response()->json(['data' => array_map(function ($m) {
            $unmarked = count(DocsFieldRules::unmarkedSignificant($m->id));
            $light = $unmarked > 0 ? 'red' : ($m->stale > 0 || $m->status === 'review_required' ? 'amber' : 'green');

            return [...(array) $m, 'unmarked' => $unmarked, 'coherence' => $light];
        }, $maps)]);
    }

    public function current(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid']]);
        $m = DB::selectOne(
            "select m.id, m.title, m.floor_label, m.version_number, m.status, s.name as site_name
               from risk_maps m join sites s on s.id = m.site_id
              where m.deleted_at is null and m.status in ('effective', 'review_required') and (?::uuid is null or m.site_id = ?::uuid)
              order by (m.floor_label is null) desc, m.version_number desc limit 1", [$d['site_id'] ?? null, $d['site_id'] ?? null]);

        return response()->json(['data' => $m]);
    }
}
