<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-LBA y M-MAP: aprobar el diagnóstico de línea base y el mapa de riesgos ahora exige su permiso «approve»
 * (RecordsService::APPROVAL_STATES). La ficha los da al Comité o al Supervisor SST; el Jefe SST y el consultor los siguen
 * aprobando como hasta hoy. Si la empresa quiere que solo los apruebe el comité, el administrador crea un rol personalizado
 * a partir del Jefe SST sin esos dos permisos.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    private const CODES = ['lba.baseline_assessments.approve', 'map.risk_maps.approve'];

    private const ROLES = ['sst_manager', 'sst_supervisor', 'consultant', 'committee_member'];

    public function up(): void
    {
        foreach (self::ROLES as $role) {
            DB::connection('platform')->insert('insert into role_permissions (account_id, role_id, permission_id)
                select null, r.id, p.id from roles r join permissions p on p.code = any (?::text[])
                 where r.account_id is null and r.code = ? on conflict do nothing', ['{'.implode(',', self::CODES).'}', $role]);
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from role_permissions rp using roles r, permissions p
             where rp.role_id = r.id and rp.permission_id = p.id and r.account_id is null and r.code = any (?::text[]) and p.code = any (?::text[])',
            ['{sst_manager,sst_supervisor,consultant}', '{'.implode(',', self::CODES).'}']);
    }
};
