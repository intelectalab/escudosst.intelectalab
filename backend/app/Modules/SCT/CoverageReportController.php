<?php

namespace App\Modules\SCT;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Support\Xlsx;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * GET /sct/coverage-period.xlsx?from=&to= — M-SCT §11: cobertura SCTR por periodo y trabajador. Una fila por trabajador propio
 * que estuvo activo en el periodo (o que requiere SCTR), con su cobertura de salud y de pensión en ese periodo: desde, hasta,
 * aseguradora, póliza, origen (constancia o planilla importada) y si el periodo quedó cubierto completo con ambas (RN-SCT-02).
 */
class CoverageReportController extends Controller
{
    private const ORIGIN = ['certificate' => 'Constancia', 'imported_payroll' => 'Planilla importada'];

    public function __invoke(Request $request): Response
    {
        if (! in_array('sct.sctr_coverages.read', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no ve la cobertura del SCTR.');
        }
        $d = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']],
            ['from.required' => 'Indica el inicio del periodo.', 'to.required' => 'Indica el fin del periodo.', 'to.after_or_equal' => 'El fin del periodo no puede ser anterior al inicio.']);

        return response(Xlsx::build('Cobertura SCTR del periodo', self::rows($d['from'], $d['to']), 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="cobertura-sctr-'.$d['from'].'-al-'.$d['to'].'.xlsx"',
        ]);
    }

    /** @return list<list<mixed>> filas del reporte (título, subtítulo, en blanco, encabezado y una fila por trabajador) */
    public static function rows(string $from, string $to): array
    {
        $dmy = fn (?string $v) => $v ? date('d/m/Y', strtotime($v)) : '';
        $out = [['Cobertura del SCTR por periodo y trabajador'], ['Periodo del '.$dmy($from).' al '.$dmy($to).'. Trabajadores propios activos en el periodo.'], [],
            ['Trabajador', 'Documento', 'Requiere SCTR', 'Salud desde', 'Salud hasta', 'Salud: aseguradora y póliza', 'Salud: origen',
                'Pensión desde', 'Pensión hasta', 'Pensión: aseguradora y póliza', 'Pensión: origen', 'Periodo cubierto completo']];
        $workers = DB::select(
            "select w.id, w.full_name, w.document_last4, (coalesce(ps.requires_sctr, false) or coalesce(s.requires_sctr, false)) as requires
               from workers w left join positions ps on ps.id = w.current_position_id left join sites s on s.id = w.current_site_id
              where w.deleted_at is null and (w.hire_on is null or w.hire_on <= ?::date) and (w.status in ('active', 'on_leave') or w.termination_on >= ?::date)
              order by w.full_name", [$to, $from]);
        foreach ($workers as $w) {
            $row = [(string) $w->full_name, $w->document_last4 ? '***'.$w->document_last4 : '', $w->requires ? 'Sí' : 'No'];
            $full = true;
            foreach (['health', 'pension'] as $kind) {
                $c = DB::selectOne(
                    "select min(c.covered_from) as since, max(c.covered_until) as until, string_agg(distinct concat_ws(' · ', p.insurer_name, p.policy_number), '; ') as policy,
                            string_agg(distinct c.source, ',') as sources,
                            bool_or(c.covered_from <= ?::date and c.covered_until >= ?::date) as whole
                       from sctr_coverages c join sctr_policies p on p.id = c.sctr_policy_id
                      where c.worker_id = ? and c.deleted_at is null and c.status <> 'not_covered' and p.coverage_kind = ? and p.deleted_at is null
                        and c.covered_from <= ?::date and c.covered_until >= ?::date", [$from, $to, $w->id, $kind, $to, $from]);
                if ($c->since === null) {
                    array_push($row, 'Sin cobertura', '', '', '');
                    $full = false;

                    continue;
                }
                $full = $full && (bool) $c->whole;
                array_push($row, $dmy($c->since), $dmy($c->until), (string) $c->policy,
                    implode(', ', array_map(fn ($x) => self::ORIGIN[$x] ?? $x, explode(',', (string) $c->sources))));
            }
            $row[] = $full ? 'Sí' : 'No';
            $out[] = $row;
        }

        return $out;
    }
}
