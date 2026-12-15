<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decisión del 15/12/2026: en ACT, ACC, EPP, EQE, SIM, INS, RIS, RVD, ING, MOC, HOM, ISO y SUN mandan las fichas
 * («roles no listados no tienen acceso») sobre la matriz general de docs/05 §3. La lista sale de
 * resources/registry/ficha_role_permissions.json: «quitar» se quita de los roles base (y queda opcional para los roles
 * propios de cada cuenta, Roles::optional) y «agregar» se da al rol base. Los roles propios que ya existían no se tocan.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        $list = self::list();
        $db = DB::connection('platform');
        foreach ($list['quitar'] as $role => $codes) {
            $db->delete('delete from role_permissions rp using roles r, permissions p
                          where rp.role_id = r.id and rp.permission_id = p.id and rp.account_id is null
                            and r.account_id is null and r.code = ? and p.code = any(?::text[])', [$role, '{'.implode(',', $codes).'}']);
        }
        foreach ($list['agregar'] as $role => $codes) {
            $db->insert('insert into role_permissions (account_id, role_id, permission_id)
                         select null, r.id, p.id from roles r join permissions p on p.code = any(?::text[]) and p.deleted_at is null
                          where r.account_id is null and r.code = ? on conflict do nothing', ['{'.implode(',', $codes).'}', $role]);
        }
    }

    public function down(): void
    {
        $list = self::list();
        $db = DB::connection('platform');
        foreach ($list['agregar'] as $role => $codes) {
            $db->delete('delete from role_permissions rp using roles r, permissions p
                          where rp.role_id = r.id and rp.permission_id = p.id and rp.account_id is null
                            and r.account_id is null and r.code = ? and p.code = any(?::text[])', [$role, '{'.implode(',', $codes).'}']);
        }
        foreach ($list['quitar'] as $role => $codes) {
            $db->insert('insert into role_permissions (account_id, role_id, permission_id)
                         select null, r.id, p.id from roles r join permissions p on p.code = any(?::text[]) and p.deleted_at is null
                          where r.account_id is null and r.code = ? on conflict do nothing', ['{'.implode(',', $codes).'}', $role]);
        }
    }

    /** @return array{quitar: array<string, list<string>>, agregar: array<string, list<string>>} */
    private static function list(): array
    {
        return json_decode((string) file_get_contents(resource_path('registry/ficha_role_permissions.json')), true);
    }
};
