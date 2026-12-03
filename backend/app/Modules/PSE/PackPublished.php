<?php

namespace App\Modules\PSE;

use App\Modules\NOT\Notify;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * M-PSE §7.3, §9 y §10: cuando EscudoSST publica una versión nueva de un paquete, en cada empresa que lo tiene instalado con
 * una versión anterior la instalación pasa a «actualización disponible» y se avisa al Jefe SST en el momento (campana; el
 * correo lo envía AlertDelivery, evento pse.new_version). La revisión diaria (SstAlerts) usa la misma clave y no lo repite.
 */
final class PackPublished
{
    /** @return int empresas con la instalación marcada */
    public static function announce(string $packId): int
    {
        $p = DB::connection('platform')->selectOne("select id, name, version_number from sector_packs where id = ? and status = 'published' and deleted_at is null", [$packId]);
        if (! $p) {
            return 0;
        }
        $companies = DB::connection('platform')->select('select id from companies where deleted_at is null');
        $accounts = app(AccountsService::class);
        $marked = 0;
        foreach ($companies as $c) {
            try {
                $marked += $accounts->withCompany($c->id, fn (ConnectionInterface $db) => self::forCompany($db, $c->id, $p));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $marked;
    }

    private static function forCompany(ConnectionInterface $db, string $company, object $p): int
    {
        $rows = $db->select(
            "update company_sector_packs set update_available = true, status = 'update_available', updated_at = now()
              where sector_pack_id = ? and deleted_at is null and uninstalled_at is null and status not in ('uninstalled', 'removed')
                and coalesce(installed_version, pack_version, 0) < ? returning id", [$p->id, (int) $p->version_number]);
        if (! $rows) {
            return 0;
        }
        if ($db->selectOne("select 1 as ok from feature_flags where module_code = 'PSE' and mode = 'enabled' and deleted_at is null")) {
            foreach ($rows as $r) {
                Notify::users(Notify::roles(['sst_manager']), 'pse.new_version', 'PSE', $r->id, 'Nueva versión del paquete sectorial',
                    "El paquete «{$p->name}» tiene la versión {$p->version_number}: revisa qué cambia antes de actualizar.", '/m/pse', 'normal',
                    'pse.new_version:'.$r->id.':'.$p->version_number, $company);
            }
        }

        return count($rows);
    }
}
