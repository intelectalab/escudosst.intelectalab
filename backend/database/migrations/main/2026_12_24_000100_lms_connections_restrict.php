<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL RN-AUL-43: la conexión con Moodle la configuran el administrador de cuenta, el Jefe SST y la consultora; el auditor
 * externo solo la lee y nadie más accede. RR. HH. y el supervisor SST podían crearla y borrarla, y otros cinco roles, leerla.
 * Solo cambia los permisos generales de cada rol: los que una cuenta haya dado por su lado (account_id) se respetan.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const FULL = ['hr', 'sst_supervisor'];

    private const READ = ['worker', 'management', 'committee_member', 'area_lead', 'contractor_admin'];

    public function up(): void
    {
        DB::connection('platform')->statement(
            "delete from role_permissions rp using roles r, permissions p
              where rp.role_id = r.id and rp.permission_id = p.id and rp.account_id is null and r.account_id is null
                and p.module_code = 'AUL' and p.resource = 'lms_connections'
                and r.code not in ('account_admin', 'sst_manager', 'consultant', 'external_auditor')");
    }

    public function down(): void
    {
        foreach ([[self::FULL, "p.action in ('read', 'create', 'update', 'delete', 'verify', 'sync')"], [self::READ, "p.action = 'read'"]] as [$roles, $actions]) {
            DB::connection('platform')->statement(
                "insert into role_permissions (account_id, role_id, permission_id)
                 select null, r.id, p.id from roles r join permissions p on p.module_code = 'AUL' and p.resource = 'lms_connections' and {$actions}
                  where r.account_id is null and r.code = any(?::text[]) on conflict do nothing", ['{'.implode(',', $roles).'}']);
        }
    }
};
