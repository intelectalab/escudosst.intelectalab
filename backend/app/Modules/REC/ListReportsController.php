<?php

namespace App\Modules\REC;

use App\Core\Auth\Scope;
use App\Core\Support\Xlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reportes de listas (§11 de las fichas):
 *  GET /reports/workers.xlsx?site_id=&area_id=&position_id=  M-TRB: padrón de trabajadores activos por sede, área y puesto
 *  GET /reports/users.xlsx                                   M-USR: matriz de usuarios × roles × alcances
 *  GET /reports/documents.xlsx                               M-DOC: lista maestra (código, versión vigente, vigencia, responsable)
 *  GET /reports/corrective_actions[.xlsx]                    M-ACR: acciones por origen, estado, sede y responsable; % de cierre en plazo; antigüedad de abiertas
 *  GET /reports/investigation_causes                         M-INV: causas por categoría (Pareto)
 *  GET /reports/signature_requests.xlsx                      M-FIR: firmas pendientes por módulo y responsable
 *  GET /reports/iperc_significant.xlsx                       M-IPC §11: riesgos significativos por sede y puesto y estado de implementación de sus controles
 *  GET /reports/change_requests.xlsx                         M-MOC §11: registro de cambios con su evaluación (revisiones) y estado
 *  GET /reports/procedures.xlsx                              M-PET §11: lista maestra de PETS
 *  GET /reports/legal_evaluations.xlsx?from=&to=             M-MRL §11: informe de evaluación de cumplimiento legal del periodo
 */
class ListReportsController extends FieldReportsController
{
    public function workers(Request $request): Response
    {
        $this->can('trb.workers.export');
        $where = ["w.deleted_at is null", "w.status = 'active'"];
        $args = [];
        foreach (['site_id' => 'w.current_site_id', 'area_id' => 'w.current_area_id', 'position_id' => 'w.current_position_id'] as $k => $col) {
            if (($v = $request->query($k)) && Str::isUuid((string) $v)) {
                $where[] = "{$col} = ?";
                $args[] = $v;
            }
        }
        $rows = DB::select(
            "select s.name as site, a.name as area, p.name as position, w.full_name, w.document_type, '****' || w.document_last4 as document, w.employee_code,
                    w.hire_on, w.employment_type, w.contract_type
               from workers w left join sites s on s.id = w.current_site_id left join areas a on a.id = w.current_area_id left join positions p on p.id = w.current_position_id
              where ".implode(' and ', $where).Scope::andSql('w.current_site_id', 'w.current_area_id').' order by s.name nulls last, a.name nulls last, p.name nulls last, w.full_name', $args);

        return $this->xlsx('padron-trabajadores', 'Padrón de trabajadores activos',
            ['Sede', 'Área', 'Puesto', 'Trabajador', 'Tipo de documento', 'Documento', 'Código', 'Fecha de ingreso', 'Tipo de empleo', 'Tipo de contrato'],
            array_map(fn ($r) => [$r->site, $r->area, $r->position, $r->full_name, $r->document_type, $r->document, $r->employee_code, $this->d($r->hire_on),
                $this->label('workers', 'employment_type', $r->employment_type), $this->label('workers', 'contract_type', $r->contract_type)], $rows));
    }

    public function users(): Response
    {
        $this->can('usr.memberships.read');
        $rows = DB::select(
            "select u.full_name, u.email, r.name as role, m.status, m.valid_from, m.expires_at, m.last_access_at,
                    (select string_agg(case sc.scope_type when 'site' then 'Sede: ' || s.name when 'area' then 'Área: ' || a.name when 'module' then 'Módulo: ' || sc.module_code
                              when 'contractor' then 'Contratista: ' || c.legal_name end, '; ' order by sc.scope_type)
                       from membership_scopes sc left join sites s on s.id = sc.site_id left join areas a on a.id = sc.area_id left join contractors c on c.id = sc.contractor_id
                      where sc.membership_id = m.id and sc.deleted_at is null) as scopes
               from memberships m join users u on u.id = m.user_id join roles r on r.id = m.role_id
              where m.deleted_at is null and not m.is_support_session order by u.full_name");

        return $this->xlsx('usuarios-roles-alcances', 'Matriz de usuarios, roles y alcances',
            ['Usuario', 'Correo', 'Rol', 'Alcance', 'Estado', 'Vigente desde', 'Vence', 'Último acceso'],
            array_map(fn ($r) => [$r->full_name, $r->email, $r->role, $r->scopes ?: 'Toda la empresa', $this->label('memberships', 'status', $r->status), $this->d($r->valid_from),
                $this->d($r->expires_at), $this->dt($r->last_access_at)], $rows));
    }

    public function documents(): Response
    {
        $this->can('doc.documents.read');
        $rows = DB::select(
            "select d.code, d.title, c.name as category, v.version_label, v.version_number, v.effective_on, v.effective_until, d.next_review_on, u.full_name as owner, d.status
               from documents d left join document_categories c on c.id = d.category_id left join document_versions v on v.id = d.current_version_id
               left join users u on u.id = d.owner_user_id
              where d.deleted_at is null".Scope::andSql('d.site_id', 'd.area_id').' order by d.code');

        return $this->xlsx('lista-maestra-documentos', 'Lista maestra de documentos',
            ['Código', 'Título', 'Categoría', 'Versión vigente', 'Vigente desde', 'Vigente hasta', 'Próxima revisión', 'Responsable', 'Estado'],
            array_map(fn ($r) => [$r->code, $r->title, $r->category, $r->version_label ?? ($r->version_number ? 'v'.$r->version_number : null), $this->d($r->effective_on),
                $this->d($r->effective_until), $this->d($r->next_review_on), $r->owner, $this->label('documents', 'status', $r->status)], $rows));
    }

    /**
     * M-ACR §11. «Cierre en plazo»: acción terminada (completed_at) hasta su fecha límite vigente (due_on). «Antigüedad»: días
     * desde su registro de las acciones que siguen abiertas (ni verificadas ni anuladas).
     */
    public function actions(Request $request): JsonResponse|Response
    {
        $this->can('acr.corrective_actions.read');
        $rows = DB::select(
            "select ca.code, ca.title, ca.source_type, ca.status, s.name as site, coalesce(u.full_name, w.full_name, c.legal_name) as responsible, ca.due_on, ca.completed_at,
                    ca.created_at, (ca.completed_at is not null and (ca.completed_at at time zone 'America/Lima')::date <= ca.due_on) as on_time,
                    case when ca.status not in ('verified', 'cancelled') then (current_date - (ca.created_at at time zone 'America/Lima')::date) end as age_days
               from corrective_actions ca left join sites s on s.id = ca.site_id left join users u on u.id = ca.responsible_user_id
               left join workers w on w.id = ca.responsible_worker_id left join contractors c on c.id = ca.contractor_id
              where ca.deleted_at is null".Scope::andSql('ca.site_id', 'ca.area_id').' order by ca.created_at');
        if (str_ends_with($request->path(), '.xlsx')) {
            $this->can('acr.corrective_actions.export');

            return $this->xlsx('acciones-correctivas', 'Acciones correctivas y preventivas',
                ['Código', 'Acción', 'Origen', 'Estado', 'Sede', 'Responsable', 'Fecha límite', 'Terminada', 'Cerrada en plazo', 'Días abierta'],
                array_map(fn ($r) => [$r->code, $r->title, $this->label('corrective_actions', 'source_type', $r->source_type), $this->label('corrective_actions', 'status', $r->status),
                    $r->site, $r->responsible, $this->d($r->due_on), $this->d($r->completed_at), $r->completed_at ? ($r->on_time ? 'Sí' : 'No') : '',
                    $r->age_days === null ? null : (int) $r->age_days], $rows));
        }
        $active = array_filter($rows, fn ($r) => $r->status !== 'cancelled');
        $done = array_filter($active, fn ($r) => $r->completed_at !== null);
        $open = array_filter($active, fn ($r) => $r->age_days !== null);
        $group = function (string $key, ?callable $label = null) use ($active) {
            $out = [];
            foreach ($active as $r) {
                $k = $r->{$key} ?? ($key === 'site' ? 'Sin sede' : '—');
                $out[$k] ??= ['key' => $label ? $label($k) : $k, 'total' => 0, 'open' => 0];
                $out[$k]['total']++;
                $out[$k]['open'] += $r->age_days !== null ? 1 : 0;
            }
            usort($out, fn ($a, $b) => $b['total'] <=> $a['total']);

            return $out;
        };
        usort($open, fn ($a, $b) => (int) $b->age_days <=> (int) $a->age_days);
        $ages = array_map(fn ($r) => (int) $r->age_days, $open);

        return response()->json(['data' => [
            'total' => count($active),
            'done' => count($done),
            'on_time' => count(array_filter($done, fn ($r) => $r->on_time)),
            'on_time_pct' => $done ? (int) round(count(array_filter($done, fn ($r) => $r->on_time)) * 100 / count($done)) : null,
            'open' => count($open),
            'open_avg_days' => $ages ? (int) round(array_sum($ages) / count($ages)) : null,
            'open_max_days' => $ages ? max($ages) : null,
            'oldest' => array_values(array_map(fn ($r) => ['code' => $r->code, 'title' => $r->title, 'responsible' => $r->responsible, 'age_days' => (int) $r->age_days, 'due_on' => $r->due_on],
                array_slice($open, 0, 10))),
            'by_source' => $group('source_type', fn ($k) => $this->label('corrective_actions', 'source_type', $k) ?: $k),
            'by_status' => $group('status', fn ($k) => $this->label('corrective_actions', 'status', $k) ?: $k),
            'by_site' => $group('site'),
            'by_responsible' => $group('responsible'),
        ]]);
    }

    public function causes(Request $request): JsonResponse
    {
        $this->can('inv.investigation_causes.read');
        $year = (int) $request->query('year', 0);
        $rows = DB::select(
            "select c.cause_category, count(*) as n from investigation_causes c join investigations i on i.id = c.investigation_id and i.deleted_at is null
              where c.deleted_at is null and c.cause_category is not null".($year ? ' and extract(year from coalesce(i.started_on, i.created_at::date)) = ?' : '').'
              group by c.cause_category order by n desc', $year ? [$year] : []);
        $total = array_sum(array_map(fn ($r) => (int) $r->n, $rows));
        $acc = 0;

        return response()->json(['data' => ['total' => $total, 'categories' => array_map(function ($r) use ($total, &$acc) {
            $acc += (int) $r->n;

            return ['category' => $r->cause_category, 'label' => $this->label('investigation_causes', 'cause_category', $r->cause_category) ?: $r->cause_category,
                'count' => (int) $r->n, 'pct' => $total ? round($r->n * 100 / $total, 1) : 0, 'cumulative_pct' => $total ? round($acc * 100 / $total, 1) : 0];
        }, $rows)]]);
    }

    public function pendingSignatures(): Response
    {
        $this->can('fir.signature_requests.read');
        $rows = DB::select(
            "select r.subject_module, r.subject_type, coalesce(u.full_name, w.full_name) as signer, r.role_in_document, r.created_at, r.expires_at, ru.full_name as requested_by,
                    r.reminder_count
               from signature_requests r left join users u on u.id = r.signer_user_id left join workers w on w.id = r.signer_worker_id left join users ru on ru.id = r.requested_by
              where r.deleted_at is null and r.status = 'pending' order by r.subject_module, signer, r.created_at");
        $res = Registry::data()['resources'];

        return $this->xlsx('firmas-pendientes', 'Firmas pendientes por módulo y responsable',
            ['Módulo', 'Registro', 'Firmante', 'En calidad de', 'Pedida el', 'Vence', 'Pedida por', 'Recordatorios'],
            array_map(fn ($r) => [$r->subject_module, $res[$r->subject_type]['title'] ?? $r->subject_type, $r->signer, $this->label('signature_requests', 'role_in_document', $r->role_in_document),
                $this->dt($r->created_at), $this->d($r->expires_at), $r->requested_by, (int) $r->reminder_count], $rows));
    }

    /** M-IPC §11: filas significativas de las matrices vigentes, con el avance de sus controles. */
    public function ipercSignificant(): Response
    {
        $this->can('ipc.iperc_matrices.export');
        $rows = DB::select(
            "select s.name as site, coalesce(p.name, mp.name) as position, m.code, m.title, r.row_number, r.activity, r.hazard, r.risk, r.risk_score, r.risk_level,
                    r.residual_score, r.residual_level,
                    (select count(*) from iperc_controls c where c.iperc_row_id = r.id and c.deleted_at is null) as controls,
                    (select count(*) from iperc_controls c where c.iperc_row_id = r.id and c.deleted_at is null and (c.is_existing or c.status in ('existing', 'implemented', 'verified'))) as done,
                    (select count(*) from iperc_controls c where c.iperc_row_id = r.id and c.deleted_at is null and not c.is_existing and c.status = 'proposed'
                        and c.due_on < current_date) as late,
                    (select string_agg(c.description || ' (' || case when c.is_existing or c.status = 'existing' then 'existente' when c.status = 'implemented' then 'implementado' when c.status = 'verified' then 'verificado' when c.status = 'cancelled' then 'anulado' else 'propuesto' end || ')', '; ' order by c.hierarchy)
                       from iperc_controls c where c.iperc_row_id = r.id and c.deleted_at is null) as detail
               from iperc_matrices m join iperc_rows r on r.iperc_version_id = m.current_version_id and r.deleted_at is null and r.is_significant
               left join sites s on s.id = m.site_id left join positions p on p.id = r.position_id left join positions mp on mp.id = m.position_id
              where m.deleted_at is null and m.current_version_id is not null".Scope::andSql('m.site_id', 'm.area_id').'
              order by s.name nulls last, coalesce(p.name, mp.name) nulls last, r.risk_score desc nulls last');

        return $this->xlsx('iperc-riesgos-significativos', 'Riesgos significativos y estado de controles',
            ['Sede', 'Puesto', 'Matriz', 'Fila', 'Actividad', 'Peligro', 'Riesgo', 'Nivel inicial', 'Puntaje', 'Nivel residual', 'Controles', 'Implementados', 'Vencidos', '% implementado', 'Detalle de controles'],
            array_map(fn ($r) => [$r->site ?? 'Toda la empresa', $r->position ?? 'Todos los puestos', $r->code.' · '.$r->title, (int) $r->row_number, $r->activity, $r->hazard, $r->risk,
                $this->label('iperc_rows', 'risk_level', $r->risk_level), $r->risk_score === null ? null : (int) $r->risk_score, $this->label('iperc_rows', 'residual_level', $r->residual_level),
                (int) $r->controls, (int) $r->done, (int) $r->late, (int) $r->controls ? (int) round(100 * $r->done / $r->controls) : null, (string) $r->detail], $rows));
    }

    /** M-MOC §11: cada cambio con sus revisiones por disciplina (evaluación), decisión de gerencia y verificación. */
    public function changes(): Response
    {
        $this->can('moc.change_requests.read');
        $rows = DB::select(
            "select cr.code, cr.title, cr.change_type, cr.is_temporary, cr.temporary_until, cr.impact_level, cr.introduces_new_hazards, s.name as site, u.full_name as requester,
                    cr.requested_on, cr.planned_implementation_on, cr.status, cr.management_approved_at, cr.implemented_at, cr.verified_at,
                    (select count(*) from change_reviews v where v.change_request_id = cr.id and v.deleted_at is null) as reviews,
                    (select count(*) from change_reviews v where v.change_request_id = cr.id and v.deleted_at is null and v.decision is not null) as reviewed,
                    (select string_agg(coalesce(v.review_area, 'Revisión') || ': ' || case v.decision when 'approve' then 'aprobado' when 'approve_with_conditions' then 'aprobado con condiciones' when 'reject' then 'rechazado' when 'request_info' then 'pide información' else 'pendiente' end || coalesce(' — ' || nullif(v.conditions, ''), ''), '; ' order by v.created_at)
                       from change_reviews v where v.change_request_id = cr.id and v.deleted_at is null) as detail
               from change_requests cr left join sites s on s.id = cr.site_id left join users u on u.id = cr.requested_by
              where cr.deleted_at is null".Scope::andSql('cr.site_id', 'cr.area_id').' order by cr.requested_on desc nulls last, cr.code');

        return $this->xlsx('registro-de-cambios', 'Registro de cambios (gestión del cambio)',
            ['Código', 'Cambio', 'Tipo', 'Temporal hasta', 'Impacto', 'Peligros nuevos', 'Sede', 'Solicitante', 'Solicitado', 'Implementación prevista', 'Revisiones', 'Evaluación por disciplina',
                'Aprobado por gerencia', 'Implementado', 'Verificado', 'Estado'],
            array_map(fn ($r) => [$r->code, $r->title, $this->label('change_requests', 'change_type', $r->change_type), $r->is_temporary ? $this->d($r->temporary_until) : 'Permanente',
                $this->label('change_requests', 'impact_level', $r->impact_level), $r->introduces_new_hazards ? 'Sí' : 'No', $r->site, $r->requester, $this->d($r->requested_on),
                $this->d($r->planned_implementation_on), "{$r->reviewed} de {$r->reviews}", (string) $r->detail, $this->d($r->management_approved_at), $this->d($r->implemented_at),
                $this->d($r->verified_at), $this->label('change_requests', 'status', $r->status)], $rows));
    }

    /** M-PET §11: lista maestra de procedimientos con su versión vigente. */
    public function procedures(): Response
    {
        $this->can('pet.procedures.read');
        $rows = DB::select(
            "select pr.code, pr.title, pr.procedure_type, pr.is_critical_task, s.name as site, a.name as area, po.name as position, v.version_number, v.approved_at, v.effective_on,
                    pr.next_review_on, au.full_name as approver, pr.status
               from procedures pr left join procedure_versions v on v.id = pr.current_version_id left join sites s on s.id = pr.site_id
               left join areas a on a.id = pr.area_id left join positions po on po.id = pr.position_id left join users au on au.id = v.approved_by
              where pr.deleted_at is null".Scope::andSql('pr.site_id', 'pr.area_id').' order by pr.code');

        return $this->xlsx('lista-maestra-pets', 'Lista maestra de PETS',
            ['Código', 'Procedimiento', 'Tipo', 'Tarea crítica', 'Sede', 'Área', 'Puesto', 'Versión vigente', 'Aprobado', 'Aprobado por', 'Vigente desde', 'Próxima revisión', 'Estado'],
            array_map(fn ($r) => [$r->code, $r->title, $this->label('procedures', 'procedure_type', $r->procedure_type), $r->is_critical_task ? 'Sí' : 'No', $r->site, $r->area, $r->position,
                $r->version_number ? 'v'.$r->version_number : '', $this->d($r->approved_at), $r->approver, $this->d($r->effective_on), $this->d($r->next_review_on),
                $this->label('procedures', 'status', $r->status)], $rows));
    }

    /** M-MRL §11: evaluaciones de cumplimiento legal del periodo con su resultado, evidencia y acción (resumen por resultado arriba). */
    public function legalEvaluations(Request $request): Response
    {
        $this->can('mrl.requirement_evaluations.read');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('from')) ? (string) $request->query('from') : date('Y').'-01-01';
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('to')) ? (string) $request->query('to') : date('Y-m-d');
        $rows = DB::select(
            "select n.norm_type, n.number, n.title as norm, lr.article, lr.requirement, s.name as site, e.evaluated_on, u.full_name as evaluator, e.result, e.evidence_notes,
                    ca.code as action, ca.status as action_status, e.next_evaluation_on
               from requirement_evaluations e join legal_requirements lr on lr.id = e.legal_requirement_id and lr.deleted_at is null
               left join legal_norms n on n.id = lr.legal_norm_id left join sites s on s.id = lr.site_id left join users u on u.id = e.evaluator_user_id
               left join corrective_actions ca on ca.id = e.corrective_action_id
              where e.deleted_at is null and e.evaluated_on between ?::date and ?::date".Scope::andSql('lr.site_id', 'lr.area_id').'
              order by e.evaluated_on, n.number, lr.article', [$from, $to]);
        $count = [];
        foreach ($rows as $r) {
            $count[$r->result] = ($count[$r->result] ?? 0) + 1;
        }
        $total = count($rows);
        $ok = $count['compliant'] ?? 0;
        $summary = 'Periodo '.$this->d($from).' al '.$this->d($to).' · '.$total.' evaluación(es) · cumplen: '.$ok.($total ? ' ('.round(100 * $ok / $total).' %)' : '')
            .' · '.implode(' · ', array_map(fn ($k, $n) => $this->label('requirement_evaluations', 'result', $k).": {$n}", array_keys($count), $count));

        return $this->xlsx('evaluacion-cumplimiento-legal', 'Evaluación de cumplimiento legal del periodo',
            ['Norma', 'Artículo', 'Requisito', 'Sede', 'Evaluado', 'Evaluador', 'Resultado', 'Evidencia', 'Acción', 'Estado de la acción', 'Próxima evaluación', $summary],
            array_map(fn ($r) => [trim(($r->norm_type ? $this->label('legal_norms', 'norm_type', $r->norm_type).' ' : '').(string) $r->number.' — '.(string) $r->norm), $r->article, $r->requirement,
                $r->site ?? 'Toda la empresa', $this->d($r->evaluated_on), $r->evaluator, $this->label('requirement_evaluations', 'result', $r->result), (string) $r->evidence_notes,
                $r->action, $this->label('corrective_actions', 'status', $r->action_status), $this->d($r->next_evaluation_on), ''], $rows));
    }

    private function xlsx(string $file, string $title, array $header, array $rows): Response
    {
        $c = $this->company();
        $bytes = Xlsx::build(mb_substr($title, 0, 31), [
            [mb_strtoupper($title)],
            ["{$c['legal_name']} · RUC {$c['ruc']}"],
            ['Generado: '.now('America/Lima')->format('d/m/Y H:i').' · '.count($rows).' fila(s)'],
            [],
            $header,
            ...$rows,
        ], 5);

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$file}-".date('Y-m-d').'.xlsx"',
        ]);
    }

    private function d(mixed $v): string
    {
        return $v ? date('d/m/Y', strtotime((string) $v)) : '';
    }

    private function dt(mixed $v): string
    {
        return $v ? (new \DateTimeImmutable((string) $v))->setTimezone(new \DateTimeZone('America/Lima'))->format('d/m/Y H:i') : '';
    }

    private function label(string $table, string $field, ?string $value): string
    {
        static $maps = [];
        if ($value === null || $value === '') {
            return '';
        }
        $key = "{$table}.{$field}";
        if (! isset($maps[$key])) {
            $f = Registry::has($table) ? Registry::field(Registry::data()['resources'][$table], $field) : null;
            $maps[$key] = array_column($f['options'] ?? [], 'label', 'value');
        }

        return $maps[$key][$value] ?? $value;
    }
}
