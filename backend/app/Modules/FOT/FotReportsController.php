<?php

namespace App\Modules\FOT;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reportes del fotocheck (M-FOT §11), sin datos médicos (RN-FOT-04: el requisito médico figura como «Examen médico
 * ocupacional pendiente»):
 *  GET /fot/reports/enablement[.xlsx]?credential_type_id=&area_id=   estado de habilitación por área y tipo, con los
 *                                                                     trabajadores no habilitados y el requisito que falta
 *  GET /fot/reports/verifications.xlsx?from=&to=&worker_id=&access_point_id=   historial de verificaciones por trabajador
 *                                                                     y punto de acceso (QR público, campo y portería)
 * Acotados al alcance (sede/área) de quien consulta. No los ve el trabajador ni el contratista.
 */
class FotReportsController extends Controller
{
    private const STATES = ['enabled' => 'Habilitado', 'observation' => 'Habilitado con observación', 'expiring' => 'Por vencer', 'not_enabled' => 'No habilitado',
        'revoked' => 'Revocado', 'issued' => 'Emitido'];

    public function enablement(Request $request): JsonResponse
    {
        [$groups, $rows] = $this->enablementData($request);

        return response()->json(['data' => ['groups' => $groups, 'not_enabled' => array_values(array_filter($rows, fn ($r) => $r['state'] === 'not_enabled'))]]);
    }

    public function enablementXlsx(Request $request): Response
    {
        [$groups, $rows] = $this->enablementData($request);
        $out = [['ESTADO DE HABILITACIÓN DEL FOTOCHECK POR ÁREA Y TIPO'], [$this->companyLine()], ['Generado: '.now('America/Lima')->format('d/m/Y H:i')], [],
            ['Área', 'Tipo de fotocheck', 'Total', 'Habilitados', 'Con observación', 'Por vencer', 'No habilitados', 'Revocados']];
        foreach ($groups as $g) {
            $out[] = [$g['area'], $g['type'], $g['total'], $g['enabled'], $g['observation'], $g['expiring'], $g['not_enabled'], $g['revoked']];
        }
        $out[] = [];
        $out[] = ['TRABAJADORES NO HABILITADOS Y REQUISITO QUE FALTA'];
        $out[] = ['Área', 'Tipo de fotocheck', 'Trabajador', 'Fotocheck', 'Requisito que falta', 'Vence el'];
        foreach ($rows as $r) {
            if ($r['state'] === 'not_enabled') {
                $out[] = [$r['area'], $r['type'], $r['worker'], $r['number'], implode('; ', $r['missing']), $r['expires_on'] ? date('d/m/Y', strtotime($r['expires_on'])) : ''];
            }
        }

        return $this->xlsx('Habilitación', $out, 5, 'fotochecks-habilitacion');
    }

    public function verifications(Request $request): Response
    {
        $this->canReport();
        $d = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'worker_id' => ['nullable', 'uuid'], 'access_point_id' => ['nullable', 'uuid']]);
        $from = $d['from'] ?? now('America/Lima')->startOfMonth()->toDateString();
        $to = $d['to'] ?? now('America/Lima')->toDateString();
        $sql = "select coalesce(w.full_name, concat_ws(' ', cw.first_name, cw.paternal_last_name)) as worker, c.credential_number, p.name as point, v.channel, v.result, v.verified_at,
                       u.full_name as verifier
                  from credential_verifications v join credentials c on c.id = v.credential_id
                  left join workers w on w.id = c.worker_id left join contractor_workers cw on cw.id = c.contractor_worker_id
                  left join access_points p on p.id = v.access_point_id left join users u on u.id = v.verifier_user_id
                 where (v.verified_at at time zone 'America/Lima')::date between ? and ?".Scope::andWorker('c.worker_id');
        $bind = [$from, $to];
        if (! empty($d['worker_id'])) {
            $sql .= ' and c.worker_id = ?';
            $bind[] = $d['worker_id'];
        }
        if (! empty($d['access_point_id'])) {
            $sql .= ' and v.access_point_id = ?';
            $bind[] = $d['access_point_id'];
        }
        $rows = DB::select($sql." order by 1, 3 nulls first, v.verified_at desc limit 20000", $bind);
        $channels = ['public_qr' => 'QR público', 'app_scan' => 'Verificación en campo', 'access_point' => 'Portería'];
        $results = ['enabled' => 'Habilitado', 'not_enabled' => 'No habilitado', 'expired' => 'Vencido', 'revoked' => 'Revocado', 'invalid' => 'Inválido'];
        $out = [['HISTORIAL DE VERIFICACIONES DE FOTOCHECK POR TRABAJADOR Y PUNTO DE ACCESO'], [$this->companyLine()],
            ['Del '.date('d/m/Y', strtotime($from)).' al '.date('d/m/Y', strtotime($to)).' · '.count($rows).' verificación(es)'], [],
            ['Trabajador', 'Fotocheck', 'Punto de acceso', 'Canal', 'Resultado', 'Fecha y hora', 'Verificado por']];
        foreach ($rows as $r) {
            $out[] = [$r->worker, $r->credential_number, $r->point ?? ($r->channel === 'access_point' ? 'Portería' : 'Sin punto de acceso'), $channels[$r->channel] ?? $r->channel,
                $results[$r->result] ?? $r->result, (new \DateTimeImmutable((string) $r->verified_at))->setTimezone(new \DateTimeZone('America/Lima'))->format('d/m/Y H:i'), $r->verifier];
        }

        return $this->xlsx('Verificaciones', $out, 5, "fotochecks-verificaciones-{$from}-{$to}");
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} grupos por área y tipo, y una fila por fotocheck */
    private function enablementData(Request $request): array
    {
        $this->canReport();
        $sql = "select c.id, c.credential_number, c.status, c.expires_on, c.blocking_reasons, c.observations, t.name as type,
                       coalesce(w.full_name, concat_ws(' ', cw.first_name, cw.paternal_last_name)) as worker, coalesce(a.name, case when c.contractor_worker_id is not null then 'Contratistas' end) as area
                  from credentials c join credential_types t on t.id = c.credential_type_id
                  left join workers w on w.id = c.worker_id left join areas a on a.id = w.current_area_id left join contractor_workers cw on cw.id = c.contractor_worker_id
                 where c.deleted_at is null".Scope::andWorker('c.worker_id');
        $bind = [];
        foreach (['credential_type_id' => 'c.credential_type_id', 'area_id' => 'w.current_area_id'] as $q => $col) {
            $v = (string) $request->query($q, '');
            if (Str::isUuid($v)) {
                $sql .= " and {$col} = ?";
                $bind[] = $v;
            }
        }
        $today = now('America/Lima')->toDateString();
        $soon = now('America/Lima')->addDays((int) LegalParams::number('credential_expiry_notice_days', 15))->toDateString();
        $rows = [];
        $groups = [];
        foreach (DB::select($sql.' order by area nulls last, t.name, worker', $bind) as $c) {
            $missing = json_decode((string) ($c->blocking_reasons ?? '[]'), true) ?: [];
            $obs = json_decode((string) ($c->observations ?? '[]'), true) ?: [];
            $state = match (true) {
                $c->status === 'revoked' => 'revoked',
                $c->status === 'not_enabled' || ($c->expires_on && $c->expires_on < $today) => 'not_enabled',
                $c->status === 'issued' => 'issued',
                $obs !== [] => 'observation',
                $c->status === 'expiring' || ($c->expires_on && $c->expires_on <= $soon) => 'expiring',
                default => 'enabled',
            };
            if ($state === 'not_enabled' && $missing === [] && $c->expires_on && $c->expires_on < $today) {
                $missing = ['Fotocheck vencido'];
            }
            $area = $c->area ?? 'Sin área';
            $rows[] = ['id' => $c->id, 'number' => $c->credential_number, 'worker' => $c->worker, 'area' => $area, 'type' => $c->type, 'state' => $state,
                'state_label' => self::STATES[$state], 'missing' => array_values($missing), 'observations' => array_values($obs), 'expires_on' => $c->expires_on];
            $k = $area.'|'.$c->type;
            $groups[$k] ??= ['area' => $area, 'type' => $c->type, 'total' => 0, 'enabled' => 0, 'observation' => 0, 'expiring' => 0, 'not_enabled' => 0, 'revoked' => 0, 'issued' => 0];
            $groups[$k]['total']++;
            $groups[$k][$state]++;
        }

        return [array_values($groups), $rows];
    }

    private function canReport(): void
    {
        $role = app(CompanyContext::class)->roleCode;
        if (! in_array('fot.credentials.read', Permissions::effective(), true) || in_array($role, ['worker', 'contractor_admin', 'external_learner'], true)) {
            throw ApiProblem::forbidden('Tu rol no ve los reportes de fotochecks.');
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
