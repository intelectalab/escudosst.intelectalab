<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisión completa del 11/12: permisos que la tabla «Roles y permisos» de cada ficha da a un rol y que el rol no tenía.
 * Nuevos: acr.corrective_actions.approve (M-ACR: la gerencia aprueba ampliaciones) y mag.measurements.approve (M-MAG: el
 * Jefe SST aprueba los informes de medición). Aprobar ahora exige el permiso «approve» (RecordsService::APPROVAL_STATES).
 * No se tocan los permisos del auditor externo, del trabajador ni de soporte: docs/05 §4 los limita (pendiente de decidir).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    private const NEW = [
        ['acr.corrective_actions.approve', 'ACR', 'corrective_actions', 'Aprobar · corrective_actions (ampliaciones de plazo)'],
        ['mag.measurements.approve', 'MAG', 'measurements', 'Aprobar · measurements (informe de medición)'],
    ];

    private const GRANTS = [
        'occupational_doctor' => ['acc.sst_events.update'],
        'account_admin' => ['cap.certificate_templates.update'],
        'area_lead' => ['cap.training_attendances.create', 'fir.signature_requests.create', 'map.risk_map_markers.create', 'mrl.requirement_evaluations.create',
            'pas.activity_executions.create', 'pre.budget_executions.create', 'psi.ergonomic_assessments.create'],
        'management' => ['com.committee_members.create', 'ptr.permit_approvals.create', 'acr.corrective_actions.approve'],
        'sst_manager' => ['con.client_invitations.update', 'mag.measurements.approve'],
        'contractor_admin' => ['ctr.contractors.update'],
        'sst_supervisor' => ['ctr.contractor_documents.approve', 'ipc.iperc_versions.approve', 'pas.annual_programs.approve', 'pca.training_programs.approve', 'pla.annual_plans.approve'],
        'committee_member' => ['ipc.iperc_versions.approve', 'lba.baseline_assessments.approve', 'map.risk_maps.approve'],
        'hr' => ['emo.medical_exam_orders.create', 'sun.dossier_items.create'],
        'health_staff' => ['vmd.surveillance_cases.read'],
        'trainer' => ['vta.external_learners.read'],
    ];

    public function up(): void
    {
        $db = DB::connection('platform');
        foreach (self::NEW as [$code, $module, $resource, $desc]) {
            $db->insert("insert into permissions (code, module_code, resource, action, is_sensitive, is_special, description)
                         values (?, ?, ?, 'approve', false, false, ?) on conflict (code) do nothing", [$code, $module, $resource, $desc]);
        }
        foreach (self::GRANTS as $role => $codes) {
            $db->insert('insert into role_permissions (account_id, role_id, permission_id)
                         select null, r.id, p.id from roles r join permissions p on p.code = any (?::text[])
                          where r.account_id is null and r.code = ? on conflict do nothing', ['{'.implode(',', $codes).'}', $role]);
        }
    }

    public function down(): void
    {
        $db = DB::connection('platform');
        foreach (self::GRANTS as $role => $codes) {
            $db->delete('delete from role_permissions rp using roles r, permissions p
                          where rp.role_id = r.id and rp.permission_id = p.id and r.account_id is null and r.code = ? and p.code = any (?::text[])',
                [$role, '{'.implode(',', $codes).'}']);
        }
    }
};
