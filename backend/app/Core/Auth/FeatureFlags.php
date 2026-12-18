<?php

namespace App\Core\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Modo de cada módulo para una empresa (docs/03 §7): enabled, read_only, locked o disabled_by_company.
 *
 * - Se guardan en el caché compartido (Redis en producción) por empresa: FeatureGate ya no consulta la base en cada
 *   petición.
 * - Se invalidan al cambiar la suscripción, el plan, un complemento, una excepción del Dueño o la activación de AUL/VTA
 *   (forget(), llamado tras cada refresh_feature_flags / seed_company_defaults) y en cada actualización del sistema
 *   (forgetAll(), «escudo:flags-forget» en deploy/escudo.sh).
 * - Además vencen solos a los escudo.flags.cache_seconds (red de seguridad ante un cambio hecho a mano en la base).
 *   Con 0 no se guardan (pruebas automáticas, que cambian los flags directo en la base).
 */
final class FeatureFlags
{
    private const GEN = 'escudo:flags:gen';

    /** @return array<string, string> módulo => modo */
    public static function modes(string $companyId): array
    {
        $ttl = (int) config('escudo.flags.cache_seconds', 300);
        if ($ttl <= 0) {
            return self::load($companyId);
        }

        return Cache::remember(self::key($companyId), $ttl, fn () => self::load($companyId));
    }

    public static function mode(string $companyId, string $module): string
    {
        return self::modes($companyId)[strtoupper($module)] ?? 'locked';
    }

    /** Tras cambiar los flags de la empresa. Si hay una transacción abierta, también al confirmarla. */
    public static function forget(string $companyId): void
    {
        Cache::forget(self::key($companyId));
        foreach (['pgsql', 'platform'] as $c) {
            if (DB::connection($c)->transactionLevel() > 0) {
                DB::connection($c)->afterCommit(fn () => Cache::forget(self::key($companyId)));
            }
        }
    }

    /** Todas las empresas (actualización del sistema o cambio de un plan que afecta a muchas). */
    public static function forgetAll(): void
    {
        Cache::forever(self::GEN, (int) Cache::get(self::GEN, 0) + 1);
    }

    private static function key(string $companyId): string
    {
        return 'escudo:flags:'.(int) Cache::get(self::GEN, 0).':'.$companyId;
    }

    /**
     * Se lee con la conexión de la petición (la empresa activa, con RLS), como antes del caché: así un cambio hecho dentro
     * de la misma transacción se ve en el acto.
     *
     * @return array<string, string>
     */
    private static function load(string $companyId): array
    {
        $out = [];
        foreach (DB::select('select module_code, mode from feature_flags where company_id = ? and deleted_at is null', [$companyId]) as $r) {
            $out[$r->module_code] = $r->mode;
        }

        return $out;
    }
}
