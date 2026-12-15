<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-POL §4 y §9: la gerencia aprueba los objetivos SST (pol.sst_objectives.approve) y el objetivo pasa por «aprobado» antes de
 * estar en curso: draft → approved → active («En curso», el in_progress de la ficha) → achieved / not_achieved / cancelled.
 * Los objetivos que ya estaban activos siguen igual. Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table sst_objectives drop constraint if exists sst_objectives_status_check');
        DB::statement("alter table sst_objectives add constraint sst_objectives_status_check
                       check (status = any (array['draft', 'approved', 'active', 'achieved', 'not_achieved', 'cancelled']))");

        $db = DB::connection('platform');
        $db->insert("insert into permissions (code, module_code, resource, action, is_sensitive, is_special, description)
                     values ('pol.sst_objectives.approve', 'POL', 'sst_objectives', 'approve', false, false, 'Aprobar · sst_objectives (objetivos SST)')
                     on conflict (code) do nothing");
        $db->insert("insert into role_permissions (account_id, role_id, permission_id)
                     select null, r.id, p.id from roles r join permissions p on p.code = 'pol.sst_objectives.approve'
                      where r.account_id is null and r.code = 'management' on conflict do nothing");
    }

    public function down(): void
    {
        DB::connection('platform')->delete("delete from role_permissions where permission_id in (select id from permissions where code = 'pol.sst_objectives.approve')");
        DB::update("update sst_objectives set status = 'draft' where status = 'approved'");
        DB::statement('alter table sst_objectives drop constraint if exists sst_objectives_status_check');
        DB::statement("alter table sst_objectives add constraint sst_objectives_status_check
                       check (status = any (array['draft', 'active', 'achieved', 'not_achieved', 'cancelled']))");
    }
};
