<?php

namespace App\Modules\PSI;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\ImprovementRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Descanso sentado por puesto (Ley 32721, ESC-PSI-06):
 *  GET  /psi/standing-rest                        umbral, plazo de adecuación y cada puesto con su esquema, su verificación y su estado
 *  POST /psi/standing-rest                        declara el esquema de un puesto (individual, rotativo o exceptuado)
 *  POST /psi/standing-rest/{position}/inspection  programa la verificación con la plantilla «Verificación del descanso sentado»
 */
class StandingRestController extends Controller
{
    public function index(): JsonResponse
    {
        $this->can('psi.ergonomic_assessments.read');
        $can = Permissions::effective();

        return response()->json(['data' => [
            'hours' => StandingRest::hours(), 'deadline' => StandingRest::deadline(), 'positions' => StandingRest::positions(),
            'can_declare' => in_array('psi.ergonomic_assessments.create', $can, true),
            'can_inspect' => in_array('ins.inspections.create', $can, true) && self::insOn(),
        ]]);
    }

    public function store(Request $request, RecordsService $records): JsonResponse
    {
        $this->can('psi.ergonomic_assessments.create');
        $d = $request->validate([
            'position_id' => ['required', 'uuid'], 'assessed_on' => ['required', 'date_format:Y-m-d'], 'standing_hours' => ['required', 'numeric', 'between:0,24'],
            'mode' => ['nullable', 'in:individual,rotating,exempt'], 'seats' => ['nullable', 'integer', 'between:1,100000'], 'rotation_rule' => ['nullable', 'string', 'max:2000'],
            'exempt_reason' => ['nullable', 'in:inherent,safety'], 'exempt_detail' => ['nullable', 'string', 'max:2000'], 'equivalent_measures' => ['nullable', 'string', 'max:2000'],
        ], ['position_id.required' => 'Elige el puesto.', 'standing_hours.required' => 'Indica cuántas horas seguidas está de pie.']);
        $hours = (float) $d['standing_hours'];
        $limit = StandingRest::hours();
        $need = function (string $field, string $message) use ($d): void {
            if (trim((string) ($d[$field] ?? '')) === '') {
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $message, ['errors' => [$field => [$message]]]);
            }
        };
        $scheme = ['standing_hours' => $hours, 'mode' => null, 'workers' => null, 'threshold' => $limit];
        if ($hours >= $limit) {
            $need('mode', "Con {$this->n($limit)} horas o más seguidas de pie se declara el esquema de asientos (Ley 32721).");
            $scheme['mode'] = $d['mode'];
            $scheme['workers'] = (int) DB::selectOne("select count(*) as n from workers where current_position_id = ? and status = 'active' and deleted_at is null", [$d['position_id']])->n;
            if ($d['mode'] === 'exempt') {
                $need('exempt_reason', 'Indica por qué se exceptúa: la postura de pie es propia del trabajo o hay un riesgo de seguridad.');
                $need('exempt_detail', 'Explica la excepción de este puesto.');
                $need('equivalent_measures', 'Registra qué se hace en su lugar: pausas activas, rotación de tareas o descansos equivalentes.');
                $scheme += ['exempt_reason' => $d['exempt_reason'], 'exempt_detail' => trim($d['exempt_detail']), 'equivalent_measures' => trim($d['equivalent_measures'])];
            } else {
                $need('seats', 'Indica cuántos asientos con respaldo hay para el puesto.');
                $scheme['seats'] = (int) $d['seats'];
                if ($d['mode'] === 'rotating') {
                    $need('rotation_rule', 'Escribe la regla de rotación: cada cuánto y en qué orden se usa el asiento.');
                    $scheme['rotation_rule'] = trim($d['rotation_rule']);
                }
            }
        }
        $area = DB::selectOne('select area_id from positions where id = ? and deleted_at is null', [$d['position_id']]);
        $row = ImprovementRules::special(fn () => $records->create(Registry::resource('PSI', 'ergonomic_assessments'), array_filter([
            'position_id' => $d['position_id'], 'area_id' => $area?->area_id, 'method' => StandingRest::METHOD, 'assessed_on' => $d['assessed_on'],
            'assessor_user_id' => (string) auth()->id(), 'findings' => $this->summary($scheme), 'status' => 'completed',
        ], fn ($x) => $x !== null)));
        DB::update('update ergonomic_assessments set checklist = ?::jsonb where id = ?', [json_encode($scheme, JSON_UNESCAPED_UNICODE), $row['id']]);

        return response()->json(['data' => ['id' => $row['id'], 'required' => $hours >= $limit]], 201);
    }

    public function inspect(Request $request, string $position, RecordsService $records): JsonResponse
    {
        $this->can('ins.inspections.create');
        if (! self::insOn()) {
            throw new ApiProblem(403, 'module_not_in_plan', 'No disponible', 'Inspecciones no está activo en tu empresa.', ['module' => 'INS']);
        }
        $d = $request->validate(['scheduled_on' => ['required', 'date_format:Y-m-d'], 'site_id' => ['nullable', 'uuid'], 'inspector_user_id' => ['nullable', 'uuid']],
            ['scheduled_on.required' => 'Indica la fecha de la verificación.']);
        $p = collect(StandingRest::positions())->firstWhere('id', $position) ?? throw ApiProblem::notFound('El puesto no existe.');
        if (! in_array($p->scheme['mode'] ?? null, ['individual', 'rotating'], true)) {
            throw new ApiProblem(409, 'conflict', 'Falta el esquema', 'Declara primero el esquema de asientos del puesto.');
        }
        $site = $p->site_id ?? $d['site_id'] ?? null;
        if (! $site) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'El puesto no tiene área con sede: elige la sede que se verifica.', ['errors' => ['site_id' => ['Elige la sede.']]]);
        }
        $area = DB::selectOne('select area_id from positions where id = ?', [$position])?->area_id;
        $tpl = DB::selectOne("select id from inspection_templates where inspection_type = 'standing_rest' and status = 'active' and deleted_at is null order by company_id nulls last, version_number desc limit 1");
        if (! $tpl) {
            throw new ApiProblem(409, 'conflict', 'Sin plantilla', 'No hay una plantilla activa de tipo «Descanso sentado».');
        }
        $row = $records->create(Registry::resource('INS', 'inspections'), array_filter([
            'template_id' => $tpl->id, 'title' => mb_substr("Descanso sentado · {$p->name}", 0, 300), 'inspection_type' => 'standing_rest', 'site_id' => $site, 'area_id' => $p->site_id ? $area : null,
            'position_id' => $position, 'scheduled_on' => $d['scheduled_on'], 'inspector_user_id' => $d['inspector_user_id'] ?? (string) auth()->id(),
        ], fn ($x) => $x !== null));

        return response()->json(['data' => ['id' => $row['id'], 'code' => $row['code'] ?? null]], 201);
    }

    private function summary(array $s): string
    {
        $h = $this->n($s['standing_hours']).' h seguidas de pie';

        return match ($s['mode']) {
            'individual' => "{$h}. Asiento individual: {$s['seats']} asiento(s) para {$s['workers']} trabajador(es).",
            'rotating' => "{$h}. Asientos rotativos: {$s['seats']} asiento(s) para {$s['workers']} trabajador(es). Regla: {$s['rotation_rule']}",
            'exempt' => "{$h}. Exceptuado (".($s['exempt_reason'] === 'safety' ? 'riesgo de seguridad' : 'postura propia del trabajo')."): {$s['exempt_detail']} En su lugar: {$s['equivalent_measures']}",
            default => "{$h}: por debajo de {$this->n($s['threshold'])} h, no exige esquema de asientos.",
        };
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }

    private static function insOn(): bool
    {
        return (bool) DB::selectOne("select 1 as ok from feature_flags where module_code = 'INS' and mode = 'enabled' and deleted_at is null");
    }

    private function can(string $p): void
    {
        if (app(CompanyContext::class)->roleCode === 'worker') {
            throw ApiProblem::forbidden('Tu rol no ve el descanso sentado de los puestos.');   // el rol lee PSI para lo suyo, que llega por /me/worker
        }
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede hacer esto en Descanso sentado.');
        }
    }
}
