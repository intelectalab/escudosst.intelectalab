<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decisión del 15/12/2026 (dueña del producto): el Administrador de cuenta tiene todo lo del Jefe SST (gestionar y aprobar
 * en todos los módulos SST) además de lo suyo (usuarios, plan, facturación, empresas y API). Se aparta de docs/05 §1 y §3.
 * Los datos médicos siguen cerrados (docs/05 §4). La lista está en resources/registry/account_admin_full_sst.json.
 * Una empresa que quiera separar funciones crea un rol propio basado en el administrador con menos permisos.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::connection('platform')->insert('insert into role_permissions (account_id, role_id, permission_id)
            select null, r.id, p.id from roles r join permissions p on p.code = any(?::text[]) and p.deleted_at is null
             where r.account_id is null and r.code = ? on conflict do nothing', ['{'.implode(',', self::codes()).'}', 'account_admin']);
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from role_permissions rp using roles r, permissions p
            where rp.role_id = r.id and rp.permission_id = p.id and rp.account_id is null
              and r.account_id is null and r.code = ? and p.code = any(?::text[])', ['account_admin', '{'.implode(',', self::codes()).'}']);
    }

    /** @return list<string> */
    private static function codes(): array
    {
        return json_decode((string) file_get_contents(resource_path('registry/account_admin_full_sst.json')), true)['agregar']['account_admin'];
    }
};
