<?php

namespace App\Core\Auth;

use App\Core\Http\Middleware\FeatureGate;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Permisos efectivos del usuario en la empresa activa (RN-USR-02):
 * los del rol de su membresía, recortados por los módulos habilitados
 * (enabled; en read_only solo las acciones de lectura). Vale igual para un rol personalizado de la cuenta: sus
 * role_permissions (por role_id) son un subconjunto de las de su rol base (App\Modules\USR\Services\CustomRolesService).
 * Se recortan además por los módulos permitidos de la membresía (allowed_modules / membership_scopes «module», App\Core\Auth\Scope);
 * el recorte por sede/área se aplica a los registros (Scope::condition), no a los permisos.
 * El caché es por proceso: flush() tras cambiar un rol o la membresía.
 */
final class Permissions
{
    private const READ_ACTIONS = ['read', 'read_sensitive', 'export', 'verify', 'track'];

    /** Módulos con datos de salud: soporte nunca los ve (docs/05 §4.6, includes_medical siempre false). */
    public const MEDICAL_MODULES = ['EMO', 'VMD', 'DES', 'PSI'];

    /** @var array<string, list<string>> */
    private static array $cache = [];

    /**
     * @return list<string>
     */
    public static function effective(): array
    {
        $membershipId = app(CompanyContext::class)->membershipId;
        if (! isset(self::$cache[$membershipId]) && ($mods = Scope::modules()) !== null) {
            self::$cache[$membershipId] = array_values(array_filter(self::load($membershipId),
                fn (string $code) => in_array(strtoupper(explode('.', $code, 2)[0]), $mods, true)));
        }

        return self::$cache[$membershipId] ??= self::load($membershipId);
    }

    /** @return list<string> */
    private static function load(string $membershipId): array
    {
        // Sesión de soporte (docs/05 §4.6): solo lectura de los módulos que la empresa tiene, nunca datos médicos ni la
        // salud de una persona en otros módulos (SupportPrivacy) ni permisos sensibles, sin importar los permisos del rol platform_support.
        $support = (bool) DB::selectOne('select is_support_session as s from memberships where id = ?', [$membershipId])?->s;
        if ($support) {
            return array_values(array_filter(array_map(fn ($row) => $row->code, DB::select(
                "select p.code
                   from permissions p
                   join feature_flags f on f.module_code = p.module_code and f.deleted_at is null
                   join memberships ms on ms.company_id = f.company_id and ms.id = ?
                  where p.deleted_at is null and p.action = 'read' and not p.is_sensitive
                    and p.module_code <> all(?::text[]) and f.mode in ('enabled', 'read_only')
                  order by p.code",
                [$membershipId, '{'.implode(',', SupportPrivacy::MODULES).'}']
            )), fn (string $code) => ! SupportPrivacy::blocks($code)));
        }

        return array_map(
            fn ($row) => $row->code,
            DB::select(
                "select p.code
                   from memberships ms
                   join role_permissions rp on rp.role_id = ms.role_id
                   join permissions p on p.id = rp.permission_id and p.deleted_at is null
                   join feature_flags f on f.module_code = p.module_code and f.company_id = ms.company_id and f.deleted_at is null
                  where ms.id = ?
                    and (f.mode = 'enabled' or (f.mode = 'read_only' and p.action = any(?::text[]))
                         -- M-VTA RN-VTA-21: desactivado por la empresa, el módulo queda en solo lectura (FeatureGate::READ_ONLY_WHEN_DISABLED).
                         or (f.mode = 'disabled_by_company' and p.module_code = any(?::text[]) and p.action = any(?::text[])))
                  order by p.code",
                [$membershipId, '{'.implode(',', self::READ_ACTIONS).'}', '{'.implode(',', FeatureGate::READ_ONLY_WHEN_DISABLED).'}', '{'.implode(',', self::READ_ACTIONS).'}']
            )
        );
    }

    public static function flush(): void
    {
        self::$cache = [];
        Scope::flush();
    }
}
