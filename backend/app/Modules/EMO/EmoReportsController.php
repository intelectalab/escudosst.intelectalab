<?php

namespace App\Modules\EMO;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reportes de EMO (M-EMO §11), solo con datos de la base principal: nunca hallazgos, diagnósticos ni restricciones clínicas.
 *  GET /emo/reports/compliance[.xlsx]   cumplimiento de EMO por sede y por puesto: trabajadores activos con EMO vigente,
 *                                       por vencer (emo_due_notice_days), vencido o sin EMO, y % de cumplimiento
 *  GET /emo/reports/fitness             aptitud agregada (apto, apto con restricciones, no apto, sin aptitud vigente) en total y
 *                                       por sede; un grupo menor a min_group_size no se muestra (protege datos de salud)
 *  GET /emo/reports/restrictions[.xlsx] trabajadores con restricciones funcionales vigentes (texto operativo, sin diagnóstico)
 * Acotados al alcance (sede/área) de quien consulta. No los ve el trabajador.
 */
class EmoReportsController extends Controller
{
    public function compliance(): JsonResponse
    {
        return response()->json(['data' => $this->complianceData()]);
    }

    public function complianceXlsx(): Response
    {
        $d = $this->complianceData();
        $out = [['CUMPLIMIENTO DE EXÁMENES MÉDICOS OCUPACIONALES POR SEDE Y PUESTO'], [$this->companyLine()],
            ['Generado: '.now('America/Lima')->format('d/m/Y H:i')." · Por vencer: dentro de {$d['days']} días · Sin datos clínicos"], []];
        foreach (['by_site' => 'Sede', 'by_position' => 'Puesto'] as $k => $label) {
            $out[] = [$label, 'Trabajadores activos', 'EMO vigente', 'Por vencer', 'Vencido', 'Sin EMO', '% de cumplimiento'];
            foreach ($d[$k] as $g) {
                $out[] = [$g['name'], $g['total'], $g['valid'], $g['expiring'], $g['expired'], $g['none'], $g['pct'] === null ? '' : $g['pct'].' %'];
            }
            $out[] = [];
        }

        return $this->xlsx('Cumplimiento EMO', $out, 5, 'emo-cumplimiento');
    }

    public function fitness(): JsonResponse
    {
        $this->canRead('emo.fitness_status.read');
        $min = (int) LegalParams::number('min_group_size', 5);
        $rows = DB::select(
            "select coalesce(s.name, 'Sin sede') as site, case when f.id is null or f.status in ('pending', 'expired') or (f.valid_until is not null and f.valid_until < current_date) then 'none'
                    else f.status end as state
               from workers w left join sites s on s.id = w.current_site_id
               left join fitness_status f on f.worker_id = w.id and f.is_current and f.deleted_at is null
              where w.deleted_at is null and w.status = 'active'".Scope::andTable('workers', 'w'));
        $count = function (array $list) use ($min): array {
            $n = count($list);
            $by = array_count_values(array_column($list, 'state'));
            $shown = $n >= $min;

            return ['total' => $n, 'shown' => $shown,
                'fit' => $shown ? ($by['fit'] ?? 0) : null, 'fit_with_restrictions' => $shown ? ($by['fit_with_restrictions'] ?? 0) : null,
                'unfit' => $shown ? ($by['unfit'] ?? 0) : null, 'none' => $shown ? ($by['none'] ?? 0) : null];
        };
        $sites = [];
        foreach ($rows as $r) {
            $sites[$r->site][] = (array) $r;
        }
        ksort($sites);

        return response()->json(['data' => ['min_group' => $min, 'total' => $count(array_map(fn ($r) => (array) $r, $rows)),
            'by_site' => array_map(fn ($name, $list) => ['name' => $name] + $count($list), array_keys($sites), array_values($sites))]]);
    }

    public function restrictions(): JsonResponse
    {
        return response()->json(['data' => $this->restrictionRows()]);
    }

    public function restrictionsXlsx(): Response
    {
        $rows = $this->restrictionRows();
        $out = [['TRABAJADORES CON RESTRICCIONES FUNCIONALES'], [$this->companyLine()],
            ['Generado: '.now('America/Lima')->format('d/m/Y H:i').' · Solo la restricción operativa, sin diagnósticos · '.count($rows).' trabajador(es)'], [],
            ['Trabajador', 'Sede', 'Área', 'Puesto', 'Restricción funcional', 'Vigente hasta']];
        foreach ($rows as $r) {
            $out[] = [$r->full_name, $r->site, $r->area, $r->position, $r->work_restrictions, $r->valid_until ? date('d/m/Y', strtotime($r->valid_until)) : ''];
        }

        return $this->xlsx('Restricciones', $out, 5, 'emo-restricciones-funcionales');
    }

    /** @return array{days: int, by_site: list<array<string, mixed>>, by_position: list<array<string, mixed>>} */
    private function complianceData(): array
    {
        $this->canRead('emo.medical_exam_orders.read');
        $days = (int) LegalParams::number('emo_due_notice_days', 30);
        // Mismo criterio que la programación de EMO (EmoScheduleController::due): sin EMO, vencido, por vencer o vigente.
        $rows = DB::select(
            "select coalesce(s.name, 'Sin sede') as site, coalesce(p.name, 'Sin puesto') as position,
                    case when f.id is null then 'none' when f.valid_until is not null and f.valid_until < current_date then 'expired'
                         when f.valid_until is not null and f.valid_until <= current_date + ?::int then 'expiring' else 'valid' end as state
               from workers w left join sites s on s.id = w.current_site_id left join positions p on p.id = w.current_position_id
               left join fitness_status f on f.worker_id = w.id and f.is_current and f.deleted_at is null and f.status <> 'pending'
              where w.deleted_at is null and w.status = 'active'".Scope::andTable('workers', 'w'), [$days]);
        $group = function (string $key) use ($rows): array {
            $g = [];
            foreach ($rows as $r) {
                $k = $r->{$key};
                $g[$k] ??= ['name' => $k, 'total' => 0, 'valid' => 0, 'expiring' => 0, 'expired' => 0, 'none' => 0];
                $g[$k]['total']++;
                $g[$k][$r->state]++;
            }
            ksort($g);

            // Cumplen quienes tienen EMO vigente (incluye el que está por vencer).
            return array_values(array_map(fn ($x) => $x + ['pct' => $x['total'] ? round(($x['valid'] + $x['expiring']) * 100 / $x['total'], 1) : null], $g));
        };

        return ['days' => $days, 'by_site' => $group('site'), 'by_position' => $group('position')];
    }

    /** @return list<object> */
    private function restrictionRows(): array
    {
        $this->canRead('emo.fitness_status.read');

        return DB::select(
            "select w.id as worker_id, w.full_name, s.name as site, a.name as area, p.name as position, f.work_restrictions, f.valid_until
               from fitness_status f join workers w on w.id = f.worker_id
               left join sites s on s.id = w.current_site_id left join areas a on a.id = w.current_area_id left join positions p on p.id = w.current_position_id
              where f.is_current and f.deleted_at is null and w.deleted_at is null and w.status = 'active'
                and f.status = 'fit_with_restrictions' and coalesce(trim(f.work_restrictions), '') <> ''
                and (f.valid_until is null or f.valid_until >= current_date)".Scope::andTable('workers', 'w').'
              order by s.name nulls last, a.name nulls last, w.full_name');
    }

    private function canRead(string $perm): void
    {
        if (! in_array($perm, Permissions::effective(), true) || in_array(app(CompanyContext::class)->roleCode, ['worker', 'external_learner', 'contractor_admin'], true)) {
            throw ApiProblem::forbidden('Tu rol no ve los reportes de exámenes médicos.');
        }
    }

    private function companyLine(): string
    {
        $c = DB::selectOne('select legal_name, ruc from companies where id = ?', [app(CompanyContext::class)->companyId]);

        return trim(($c->legal_name ?? '').' · RUC '.trim((string) ($c->ruc ?? '')));
    }

    private function xlsx(string $sheet, array $rows, int $header, string $file): Response
    {
        return response(Xlsx::build($sheet, $rows, $header), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$file}.xlsx\"",
        ]);
    }
}
