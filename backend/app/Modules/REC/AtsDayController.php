<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /ats/day?date=AAAA-MM-DD — M-ATS SCR-ATS-01 «ATS del día»: los ATS de la fecha agrupados por área, con cada participante
 * y la hora en que firmó (o «sin firmar»).
 */
class AtsDayController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! in_array('ats.ats_forms.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve los ATS.');
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date')) ? (string) $request->query('date') : now('America/Lima')->toDateString();
        $forms = DB::select(
            "select f.id, f.code, f.task, f.work_location, f.status, f.is_high_risk, coalesce(a.name, 'Sin área') as area, s.name as site, u.full_name as supervisor
               from ats_forms f left join areas a on a.id = f.area_id left join sites s on s.id = f.site_id left join users u on u.id = f.supervisor_user_id
              where f.deleted_at is null and f.performed_on = ?::date".Scope::andSql('f.site_id', 'f.area_id').'
              order by s.name nulls last, a.name nulls last, f.code', [$date]);
        $people = [];
        if ($forms) {
            $ids = array_column($forms, 'id');
            foreach (DB::select(
                "select p.ats_form_id, p.role, p.signed_at, p.late_signature,
                        coalesce(w.full_name, concat_ws(' ', cw.first_name, cw.paternal_last_name, cw.maternal_last_name)) as name
                   from ats_participants p left join workers w on w.id = p.worker_id left join contractor_workers cw on cw.id = p.contractor_worker_id
                  where p.deleted_at is null and p.ats_form_id in (".implode(',', array_fill(0, count($ids), '?')).') order by p.signed_at nulls last, name', $ids) as $p) {
                $people[$p->ats_form_id][] = ['name' => $p->name, 'role' => $p->role, 'signed_at' => $p->signed_at, 'late' => (bool) $p->late_signature];
            }
        }
        $areas = [];
        foreach ($forms as $f) {
            $key = ($f->site ? $f->site.' · ' : '').$f->area;
            $areas[$key][] = ['id' => $f->id, 'code' => $f->code, 'task' => $f->task, 'location' => $f->work_location, 'status' => $f->status,
                'high_risk' => (bool) $f->is_high_risk, 'supervisor' => $f->supervisor, 'participants' => $people[$f->id] ?? []];
        }

        return response()->json(['data' => ['date' => $date, 'areas' => array_map(fn ($k, $v) => ['area' => $k, 'forms' => $v], array_keys($areas), $areas)]]);
    }
}
