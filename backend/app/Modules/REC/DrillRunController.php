<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Http\Controllers\Controller;
use App\Modules\REC\Rules\FieldOpsRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * M-SIM SCR-SIM-02 «Ejecutar simulacro»:
 *  GET  /sim/drills/{id}/run   simulacro, meta de evacuación de la sede y trabajadores activos de la sede (con su marca si ya se registró)
 *  POST /sim/drills/{id}/run   {alarm_time, evacuation_complete_time, attendees: [{worker_id, role}]}: guarda los tiempos (RN-SIM-01),
 *                              la asistencia por trabajador presente (RN-SIM-08) y deja el simulacro «ejecutado» con el mismo
 *                              servicio de registros (reglas, avisos y bitácora). Devuelve quiénes no participaron.
 *  POST /sim/drills/{id}/evaluation  evaluación por criterios y observaciones (SCR-SIM-03).
 *  También el conteo por zona segura (zone_counts, SCR-SIM-02), el calendario por sede (SCR-SIM-01) y las brigadas con el estado
 *  de capacitación de cada brigadista (SCR-SIM-04).
 */
class DrillRunController extends Controller
{
    public function show(string $id): JsonResponse
    {
        $this->can('sim.drills.read');
        $d = $this->drill($id);

        return response()->json(['data' => $this->payload($d)]);
    }

    public function save(Request $request, string $id, RecordsService $records): JsonResponse
    {
        $this->can('sim.drills.update');
        $this->can('sim.drill_participants.create');
        $d = $this->drill($id);
        if (in_array($d->status, ['evaluated', 'closed', 'cancelled'], true)) {
            throw new ApiProblem(409, 'conflict', 'No se modifica', $d->status === 'cancelled' ? 'El simulacro está cancelado.' : 'El simulacro ya fue evaluado: no se modifica.');
        }
        $v = $request->validate([
            'alarm_time' => ['required', 'date'],
            'evacuation_complete_time' => ['required', 'date', 'after_or_equal:alarm_time'],
            'attendees' => ['array', 'max:2000'],
            'attendees.*.worker_id' => ['required', 'uuid'],
            'attendees.*.role' => ['nullable', 'in:participant,brigadist,observer,evaluator'],
            'zone_counts' => ['nullable', 'array', 'max:50'],
            'zone_counts.*.zone' => ['required', 'string', 'max:120'],
            'zone_counts.*.count' => ['required', 'integer', 'min:0', 'max:100000'],
        ], ['zone_counts.*.count.min' => 'El conteo de una zona segura no puede ser negativo.', 'zone_counts.*.zone.required' => 'Pon el nombre de la zona segura.',
            'alarm_time.required' => 'Marca la hora de la alarma.', 'evacuation_complete_time.required' => 'Marca la hora en que terminó la evacuación.',
            'evacuation_complete_time.after_or_equal' => 'La evacuación no puede terminar antes de la alarma.']);
        $alarm = new \DateTimeImmutable($v['alarm_time']);
        $done = new \DateTimeImmutable($v['evacuation_complete_time']);
        $seconds = $done->getTimestamp() - $alarm->getTimestamp();
        $att = collect($v['attendees'] ?? [])->keyBy('worker_id');
        // SCR-SIM-02: conteo por zona segura (se guarda solo con nombre; las zonas repetidas se suman).
        $zones = collect($v['zone_counts'] ?? [])->map(fn ($z) => ['zone' => trim($z['zone']), 'count' => (int) $z['count']])->filter(fn ($z) => $z['zone'] !== '')
            ->groupBy('zone')->map(fn ($g, $zone) => ['zone' => $zone, 'count' => $g->sum('count')])->values()->all();
        $resDrill = Registry::resource('SIM', 'drills');
        $resPart = Registry::resource('SIM', 'drill_participants');

        DB::transaction(function () use ($records, $resDrill, $resPart, $d, $att, $alarm, $done, $seconds, $zones) {
            $existing = collect(DB::select('select id, worker_id from drill_participants where drill_id = ? and worker_id is not null and deleted_at is null', [$d->id]))->keyBy('worker_id');
            foreach ($att as $w => $a) {
                $role = $a['role'] ?? 'participant';
                if ($e = $existing->get($w)) {
                    $records->update($resPart, $e->id, ['attended' => true, 'role' => $role]);
                } else {
                    $records->create($resPart, ['drill_id' => $d->id, 'worker_id' => $w, 'role' => $role, 'attended' => true]);
                }
            }
            foreach ($existing as $w => $e) {
                if (! $att->has($w)) {
                    $records->update($resPart, $e->id, ['attended' => false]);
                }
            }
            $records->update($resDrill, $d->id, ['alarm_time' => $alarm->format(DATE_ATOM), 'evacuation_complete_time' => $done->format(DATE_ATOM),
                'evacuation_time_seconds' => $seconds, 'participants_count' => $att->count(), 'executed_at' => $alarm->format(DATE_ATOM), 'status' => 'executed']);
            DB::update('update drills set zone_counts = ?::jsonb where id = ?', [$zones ? json_encode($zones, JSON_UNESCAPED_UNICODE) : null, $d->id]);
        });

        return response()->json(['data' => $this->payload($this->drill($id))]);
    }

    /**
     * POST /sim/drills/{id}/evaluation  {criteria: [{name, met, note}], observations}  (SCR-SIM-03): evaluación por criterios
     * (los del parámetro drill_evaluation_criteria) y observaciones. Se registra con el simulacro ejecutado y antes de evaluarlo;
     * al evaluarlo «por mejorar» o «no satisfactorio», las observaciones pasan a su acción correctiva (RN-SIM-06).
     */
    public function evaluate(Request $request, string $id): JsonResponse
    {
        $this->can('sim.drills.update');
        $d = $this->drill($id);
        if ($d->status !== 'executed') {
            throw new ApiProblem(409, 'conflict', 'No se evalúa ahora', $d->status === 'planned' ? 'Primero registra la ejecución del simulacro.' : 'El simulacro ya fue evaluado o está cancelado.');
        }
        $v = $request->validate([
            'criteria' => ['array', 'max:50'],
            'criteria.*.name' => ['required', 'string', 'max:200'],
            'criteria.*.met' => ['nullable', 'boolean'],
            'criteria.*.note' => ['nullable', 'string', 'max:500'],
            'observations' => ['nullable', 'string', 'max:4000'],
        ]);
        $criteria = array_map(fn ($c) => ['name' => $c['name'], 'met' => $c['met'] ?? null, 'note' => $c['note'] ?? null], $v['criteria'] ?? []);
        $failed = array_map(fn ($c) => $c['name'].($c['note'] ? " ({$c['note']})" : ''), array_filter($criteria, fn ($c) => $c['met'] === false));
        $evaluation = ['criteria' => $criteria, 'observations' => trim((string) ($v['observations'] ?? '')) ?: null, 'not_met' => array_values($failed)];
        DB::update('update drills set evaluation = ?::jsonb, updated_by = ?, updated_at = now() where id = ?',
            [json_encode($evaluation, JSON_UNESCAPED_UNICODE), (string) auth()->id(), $d->id]);

        return response()->json(['data' => $this->payload($this->drill($id))]);
    }

    /** GET /sim/drills/{id}/report — datos del informe de simulacro para imprimir (M-SIM §salidas «informe de simulacro»). */
    public function report(string $id): JsonResponse
    {
        $this->can('sim.drills.read');
        $d = $this->drill($id);
        $c = DB::selectOne('select legal_name, trade_name, ruc from companies where id = ?', [$d->company_id]);
        $present = DB::select('select w.full_name, p.role from drill_participants p join workers w on w.id = p.worker_id
                                where p.drill_id = ? and p.attended and p.deleted_at is null order by w.full_name', [$d->id]);

        return response()->json(['data' => $this->payload($d) + [
            'company' => ['name' => $c->trade_name ?: $c->legal_name, 'legal_name' => $c->legal_name, 'ruc' => trim((string) $c->ruc)],
            'details' => ['drill_type' => $d->drill_type, 'scenario' => $d->scenario, 'objectives' => $d->objectives, 'is_announced' => $d->is_announced,
                'executed_at' => $d->executed_at, 'result' => $d->result, 'external_entity' => $d->external_entity, 'participants_count' => $d->participants_count],
            'present' => array_map(fn ($p) => ['full_name' => $p->full_name, 'role' => $p->role], $present),
        ]]);
    }

    /**
     * GET /sim/calendar?year=&site_id=  SCR-SIM-01: calendario de simulacros por sede (programados y ejecutados del año) con su
     * estado y tiempo de evacuación.
     */
    public function calendar(Request $request): JsonResponse
    {
        $this->can('sim.drills.read');
        $v = $request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:2100'], 'site_id' => ['nullable', 'uuid']]);
        $year = (int) ($v['year'] ?? now('America/Lima')->year);
        $rows = DB::select(
            "select d.id, d.code, d.title, d.drill_type, d.status, d.result, d.site_id, s.name as site_name,
                    coalesce(d.executed_at, d.scheduled_at) as on_date, d.scheduled_at, d.executed_at, d.evacuation_time_seconds, s.evacuation_target_seconds
               from drills d join sites s on s.id = d.site_id
              where d.deleted_at is null and extract(year from coalesce(d.executed_at, d.scheduled_at) at time zone 'America/Lima') = ?
                and (?::uuid is null or d.site_id = ?::uuid)
              order by s.name, coalesce(d.executed_at, d.scheduled_at)", [$year, $v['site_id'] ?? null, $v['site_id'] ?? null]);

        return response()->json(['data' => ['year' => $year, 'drills' => array_map(fn ($r) => [...(array) $r,
            'evacuation_time_seconds' => $r->evacuation_time_seconds === null ? null : (int) $r->evacuation_time_seconds,
            'evacuation_target_seconds' => $r->evacuation_target_seconds === null ? null : (int) $r->evacuation_target_seconds], $rows)]]);
    }

    /**
     * GET /sim/brigades?site_id=  SCR-SIM-04: brigadas por sede con su líder e integrantes y el estado de capacitación de cada
     * brigadista (RN-SIM-03: capacitación de brigada vigente, misma regla que al registrarlo).
     */
    public function brigades(Request $request): JsonResponse
    {
        if (! in_array('sim.brigades.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve las brigadas.');
        }
        $v = $request->validate(['site_id' => ['nullable', 'uuid']]);
        $brigades = DB::select(
            'select b.id, b.name, b.brigade_type, b.status, b.site_id, s.name as site_name, lw.full_name as leader
               from brigades b join sites s on s.id = b.site_id left join workers lw on lw.id = b.leader_worker_id
              where b.deleted_at is null and (?::uuid is null or b.site_id = ?::uuid) order by s.name, b.name', [$v['site_id'] ?? null, $v['site_id'] ?? null]);
        $members = $brigades ? collect(DB::select(
            "select m.brigade_id, m.worker_id, m.role, m.training_id, w.full_name, w.status as worker_status, t.title as training
               from brigade_members m join workers w on w.id = m.worker_id left join trainings t on t.id = m.training_id
              where m.deleted_at is null and m.status = 'active' and m.brigade_id = any(?::uuid[])
              order by array_position(array['leader','deputy','member'], m.role), w.full_name", ['{'.implode(',', array_column($brigades, 'id')).'}']))->groupBy('brigade_id') : collect();

        return response()->json(['data' => array_map(fn ($b) => [...(array) $b, 'members' => ($members[$b->id] ?? collect())->map(fn ($m) => [
            'worker_id' => $m->worker_id, 'full_name' => $m->full_name, 'role' => $m->role, 'training' => $m->training,
            'worker_active' => $m->worker_status === 'active',
            'trained' => FieldOpsRules::brigadeTrainingValid($m->worker_id, $b->brigade_type, $m->training_id),
        ])->values()->all()], $brigades)]);
    }

    /**
     * GET /sim/brigade-coverage — M-SIM RN-SIM-04: por sede activa, si tiene cada brigada obligatoria (parámetro
     * «sim_required_brigade_types», por configurar) activa, con líder y al menos «min_brigade_members» integrantes.
     */
    public function brigadeCoverage(): JsonResponse
    {
        if (! in_array('sim.brigades.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve las brigadas.');
        }
        $types = array_values(array_filter(LegalParams::list('sim_required_brigade_types'), 'is_string'));
        $min = max(1, (int) LegalParams::number('min_brigade_members', 2));
        $sites = [];
        if ($types) {
            foreach (DB::select("select id, name from sites where deleted_at is null and status = 'active' order by name") as $s) {
                $have = DB::select("select b.brigade_type, bool_or(b.leader_worker_id is not null and (select count(*) from brigade_members m where m.brigade_id = b.id
                                        and m.status = 'active' and m.deleted_at is null) >= ?) as ok
                                      from brigades b where b.site_id = ? and b.deleted_at is null and b.status = 'active' group by b.brigade_type", [$min, $s->id]);
                $by = array_column($have, 'ok', 'brigade_type');
                $sites[] = ['site' => $s->name, 'items' => array_map(fn ($t) => ['type' => $t, 'state' => ! array_key_exists($t, $by) ? 'missing' : ($by[$t] ? 'ok' : 'incomplete')], $types)];
            }
        }

        return response()->json(['data' => ['types' => $types, 'min_members' => $min, 'sites' => $sites]]);
    }

    private function payload(object $d): array
    {
        $target = $d->site_id ? DB::selectOne('select evacuation_target_seconds from sites where id = ?', [$d->site_id])?->evacuation_target_seconds : null;
        // M-MAP §11: zonas seguras = puntos de reunión del mapa de riesgos vigente de la sede (el mismo que se abre desde aquí).
        $map = $d->site_id ? DB::selectOne("select id from risk_maps where deleted_at is null and status in ('effective', 'review_required') and site_id = ?
                                              order by (floor_label is null) desc, version_number desc limit 1", [$d->site_id]) : null;
        $zones = $map ? array_map(fn ($z) => $z->label, DB::select("select distinct coalesce(nullif(trim(label), ''), 'Punto de reunión') as label from risk_map_markers k
                                              join risk_maps m on m.id = k.risk_map_id where m.site_id = ? and m.deleted_at is null and m.status in ('effective', 'review_required')
                                               and k.marker_type = 'assembly_point' and k.deleted_at is null order by 1", [$d->site_id])) : [];
        $workers = $d->site_id ? DB::select(
            "select w.id, w.full_name, '****' || w.document_last4 as document, a.name as area, p.attended, p.role
               from workers w left join areas a on a.id = w.current_area_id
               left join drill_participants p on p.drill_id = ? and p.worker_id = w.id and p.deleted_at is null
              where w.deleted_at is null and w.status = 'active' and w.current_site_id = ? order by a.name nulls last, w.full_name", [$d->id, $d->site_id]) : [];

        return [
            'drill' => ['id' => $d->id, 'site_id' => $d->site_id, 'code' => $d->code, 'title' => $d->title, 'drill_type' => $d->drill_type, 'status' => $d->status, 'scheduled_at' => $d->scheduled_at,
                'site' => $d->site_id ? DB::selectOne('select name from sites where id = ?', [$d->site_id])?->name : null,
                'alarm_time' => $d->alarm_time, 'evacuation_complete_time' => $d->evacuation_complete_time, 'evacuation_time_seconds' => $d->evacuation_time_seconds === null ? null : (int) $d->evacuation_time_seconds],
            'target_seconds' => $target === null ? null : (int) $target,
            'map_id' => $map?->id,
            'zones' => $zones,
            'zone_counts' => $d->zone_counts ? json_decode((string) $d->zone_counts, true) : [],
            'met' => $target !== null && $d->evacuation_time_seconds !== null ? (int) $d->evacuation_time_seconds <= (int) $target : null,
            'workers' => array_map(fn ($w) => ['id' => $w->id, 'full_name' => $w->full_name, 'document' => $w->document, 'area' => $w->area,
                'attended' => $w->attended === null ? null : (bool) $w->attended, 'role' => $w->role], $workers),
            'criteria' => array_values(array_filter((array) (json_decode(LegalParams::text('drill_evaluation_criteria', '[]'), true) ?: []), 'is_string')),
            'evaluation' => $d->evaluation ? json_decode((string) $d->evaluation, true) : null,
            'not_participated' => $d->status === 'planned' ? [] : array_values(array_map(fn ($w) => $w->full_name, array_filter($workers, fn ($w) => ! $w->attended))),
        ];
    }

    private function drill(string $id): object
    {
        return (Str::isUuid($id) ? DB::selectOne('select * from drills where id = ? and deleted_at is null', [$id]) : null) ?? throw ApiProblem::notFound('El simulacro no existe.');
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede registrar la ejecución del simulacro.');
        }
    }
}
