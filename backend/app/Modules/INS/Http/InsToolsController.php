<?php

namespace App\Modules\INS\Http;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inspecciones (M-INS):
 *  POST /ins/templates/{id}/new-version   RN-INS-04: nueva versión en borrador de la plantilla con sus ítems; al activarla, la anterior
 *                                         se retira (las inspecciones pasadas conservan la versión que usaron)
 *  GET  /ins/dashboard?year=              tablero: inspecciones del año por área con % ejecutadas, puntaje promedio y críticas
 */
class InsToolsController extends Controller
{
    /** Meses (o semanas) entre una inspección y la siguiente, por frecuencia. */
    private const FREQ = ['weekly' => '1 week', 'biweekly' => '2 weeks', 'monthly' => '1 month', 'bimonthly' => '2 months', 'quarterly' => '3 months', 'semiannual' => '6 months'];

    /**
     * INS-03 (SCR-INS-01 «Programa de inspecciones»): programa de una vez una inspección que se repite por sede, área y responsable con
     * una frecuencia. Crea cada inspección «programada» con el mismo motor de registros (mismas reglas y avisos).
     * POST /ins/inspections/series {title, inspection_type, site_id, area_id?, template_id?, inspector_user_id?, start_on, frequency, occurrences}
     */
    public function series(Request $request, RecordsService $records): JsonResponse
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'inspection_type' => ['required', 'string', 'max:40'],
            'site_id' => ['required', 'uuid'],
            'area_id' => ['nullable', 'uuid'],
            'template_id' => ['nullable', 'uuid'],
            'inspector_user_id' => ['nullable', 'uuid'],
            'start_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'frequency' => ['required', 'in:'.implode(',', array_keys(self::FREQ))],
            'occurrences' => ['required', 'integer', 'min:2', 'max:52'],
        ], ['start_on.after_or_equal' => 'La primera inspección no puede ser en el pasado.', 'occurrences.max' => 'Hasta 52 inspecciones por programación.',
            'occurrences.min' => 'Para una sola inspección usa «Nueva inspección».', 'frequency.in' => 'Elige la frecuencia de la lista.']);
        $res = Registry::resource('INS', 'inspections');
        $records->authorize($res, 'create');
        $ids = DB::transaction(function () use ($d, $records, $res) {
            $out = [];
            $date = Carbon::parse($d['start_on']);
            for ($i = 0; $i < $d['occurrences']; $i++) {
                $out[] = $records->create($res, array_filter([
                    'title' => $d['title'], 'inspection_type' => $d['inspection_type'], 'site_id' => $d['site_id'], 'area_id' => $d['area_id'] ?? null,
                    'template_id' => $d['template_id'] ?? null, 'inspector_user_id' => $d['inspector_user_id'] ?? null,
                    'scheduled_on' => $date->toDateString(), 'status' => 'scheduled',
                ], fn ($v) => $v !== null))['id'];
                $date = $date->copy()->add(self::FREQ[$d['frequency']]);
            }

            return $out;
        });

        return response()->json(['data' => ['created' => count($ids), 'ids' => $ids, 'last_on' => DB::selectOne('select max(scheduled_on)::text as d from inspections where id = any(?::uuid[])', ['{'.implode(',', $ids).'}'])->d]], 201);
    }

    public function newVersion(string $id): JsonResponse
    {
        if (! in_array('ins.inspection_templates.create', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no crea plantillas de inspección.');
        }
        $t = Str::isUuid($id) ? DB::selectOne('select * from inspection_templates where id = ? and deleted_at is null', [$id]) : null;
        if (! $t) {
            throw ApiProblem::notFound('La plantilla no existe o es de otra empresa.');
        }
        if (DB::selectOne("select 1 as ok from inspection_templates where previous_template_id = ? and status = 'draft' and deleted_at is null", [$t->id])) {
            throw new ApiProblem(409, 'conflict', 'Ya hay una versión en borrador', 'Ya existe una versión nueva en borrador de esta plantilla.');
        }
        $uid = (string) auth()->id();

        return DB::transaction(function () use ($t, $uid) {
            $n = (int) DB::selectOne('select coalesce(max(version_number), 0) + 1 as n from inspection_templates where code = ?', [$t->code])->n;
            $new = DB::selectOne(
                "insert into inspection_templates (company_id, code, name, inspection_type, sector, sector_pack_id, version_number, description, scoring_method, requires_signature, status, previous_template_id, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?, ?) returning id",
                [app(CompanyContext::class)->companyId, $t->code, $t->name, $t->inspection_type, $t->sector, $t->sector_pack_id, $n, $t->description, $t->scoring_method, $t->requires_signature, $t->id, $uid, $uid])->id;
            DB::insert(
                'insert into inspection_template_items (company_id, template_id, section, item_code, question, answer_type, weight, is_critical, requires_photo_on_fail, legal_reference, sort_order, created_by, updated_by)
                 select ?, ?, section, item_code, question, answer_type, weight, is_critical, requires_photo_on_fail, legal_reference, sort_order, ?, ?
                   from inspection_template_items where template_id = ? and deleted_at is null', [app(CompanyContext::class)->companyId, $new, $uid, $uid, $t->id]);

            return response()->json(['data' => ['id' => $new, 'version_number' => $n]], 201);
        });
    }

    public function dashboard(Request $request): JsonResponse
    {
        if (! in_array('ins.inspections.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve las inspecciones.');
        }
        $year = (int) ($request->query('year') ?: now('America/Lima')->year);
        $today = now('America/Lima')->toDateString();
        $rows = DB::select(
            "select coalesce(a.name, 'Sin área') as area, s.name as site,
                    count(*) filter (where i.status <> 'cancelled' and (i.scheduled_on is null or i.scheduled_on <= ?::date)) as due,
                    count(*) filter (where i.status in ('completed', 'signed', 'closed')) as done,
                    count(*) filter (where i.status = 'overdue' or (i.status in ('scheduled', 'in_progress') and i.scheduled_on < ?::date)) as overdue,
                    round(avg(i.score_pct) filter (where i.status in ('completed', 'signed', 'closed')), 1) as avg_score,
                    count(*) filter (where exists (select 1 from inspection_answers x where x.inspection_id = i.id and x.deleted_at is null and x.is_critical and x.is_compliant = false)) as critical,
                    coalesce(sum((select count(*) from findings f where f.inspection_id = i.id and f.deleted_at is null and f.status in ('open','action_assigned'))), 0) as findings_open,
                    coalesce(sum((select count(*) from findings f join corrective_actions ca on ca.id = f.corrective_action_id
                                   where f.inspection_id = i.id and f.deleted_at is null and f.status in ('open','action_assigned')
                                     and ca.deleted_at is null and ca.status in ('open','in_progress','overdue') and ca.due_on < ?::date)), 0) as findings_overdue
               from inspections i left join areas a on a.id = i.area_id left join sites s on s.id = i.site_id
              where i.deleted_at is null and extract(year from coalesce(i.scheduled_on, i.created_at::date)) = ?".Scope::andSql('i.site_id', 'i.area_id').'
              group by a.name, s.name order by s.name nulls last, a.name nulls last', [$today, $today, $today, $year]);
        foreach ($rows as $r) {
            $r->due = (int) $r->due;
            $r->done = (int) $r->done;
            $r->pct = $r->due ? (int) round(min($r->done, $r->due) * 100 / $r->due) : null;
            $r->avg_score = $r->avg_score === null ? null : (float) $r->avg_score;
        }
        $due = array_sum(array_column($rows, 'due'));
        $done = array_sum(array_column($rows, 'done'));
        $scores = array_filter(array_column($rows, 'avg_score'), fn ($x) => $x !== null);

        return response()->json(['data' => ['year' => $year, 'areas' => $rows, 'total' => ['due' => $due, 'done' => $done, 'pct' => $due ? (int) round(min($done, $due) * 100 / $due) : null,
            'avg_score' => $scores ? round(array_sum($scores) / count($scores), 1) : null, 'critical' => array_sum(array_map('intval', array_column($rows, 'critical'))),
            'findings_open' => array_sum(array_map('intval', array_column($rows, 'findings_open'))), 'findings_overdue' => array_sum(array_map('intval', array_column($rows, 'findings_overdue')))]]]);
    }

    /**
     * SCR-INS-01: programa de inspecciones en calendario: las del mes por sede, área y tipo (filtros opcionales).
     * GET /ins/calendar?month=AAAA-MM&site_id=&type=
     */
    public function calendar(Request $request): JsonResponse
    {
        if (! in_array('ins.inspections.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve las inspecciones.');
        }
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : now('America/Lima')->format('Y-m');
        $from = "{$month}-01";
        $bind = [$from, $from];
        $sql = "select i.id, i.code, i.title, i.inspection_type, i.scheduled_on, i.status, i.is_critical, s.name as site, a.name as area
                  from inspections i left join sites s on s.id = i.site_id left join areas a on a.id = i.area_id
                 where i.deleted_at is null and i.scheduled_on >= ?::date and i.scheduled_on < (?::date + interval '1 month')";
        if (Str::isUuid((string) $request->query('site_id'))) {
            $sql .= ' and i.site_id = ?';
            $bind[] = $request->query('site_id');
        }
        if (preg_match('/^[a-z_]{2,40}$/', (string) $request->query('type'))) {
            $sql .= ' and i.inspection_type = ?';
            $bind[] = $request->query('type');
        }

        return response()->json(['data' => ['month' => $month, 'items' => DB::select($sql.Scope::andSql('i.site_id', 'i.area_id').' order by i.scheduled_on, s.name, a.name', $bind)]]);
    }
}
