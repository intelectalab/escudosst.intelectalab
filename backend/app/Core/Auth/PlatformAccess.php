<?php

namespace App\Core\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Permisos del equipo de la plataforma por sección del panel (/internal/*).
 *  - Dueño (owner): todo.
 *  - Soporte (support): como dice docs/05 (ve y atiende; lo reservado al Dueño lleva el middleware «platform.owner»).
 *  - Roles propios (platform_roles): por sección, «view» (ver) o «edit» (ver y cambiar, que incluye publicar y exportar).
 *    El equipo y sus roles los administra solo el Dueño.
 */
final class PlatformAccess
{
    /** Secciones del panel: código => [nombre en pantalla, prefijos de ruta bajo /api/v1/internal]. */
    public const SECTIONS = [
        'accounts' => ['Cuentas y suscripciones', ['accounts', 'subscriptions']],
        'billing' => ['Facturación', ['billing', 'reports/invoices.xlsx']],
        'metrics' => ['Métricas', ['metrics', 'reports/accounts.xlsx']],
        'tickets' => ['Consultas de empresas', ['support-tickets']],
        'support_access' => ['Accesos de soporte', ['support-access']],
        'plans' => ['Planes y módulos', ['plans', 'addons']],
        'catalogs' => ['Catálogos globales', ['catalogs']],
        'providers' => ['Proveedores y claves', ['providers']],
        'assistant' => ['Asistente IA', ['assistant']],
        'site' => ['Sitio web', ['site']],
        'audit' => ['Bitácora de auditoría', ['audit']],
        'health' => ['Salud del sistema', ['health', 'backups']],
    ];

    /** Lo que cualquier persona del equipo puede usar (la campana del panel). */
    private const ALWAYS = ['notifications'];

    /** Roles base de docs/05: no se editan ni se borran. */
    public const BASE_ROLES = ['owner', 'support'];

    private static array $cache = [];

    public static function isBase(?string $role): bool
    {
        return in_array($role, self::BASE_ROLES, true);
    }

    /** Sección de una ruta del panel («api/v1/internal/accounts/…» → accounts); null si no es una sección con permisos. */
    public static function sectionOf(string $path): ?string
    {
        $rest = preg_replace('~^/?api/v1/internal/?~', '', $path);
        foreach (self::SECTIONS as $code => [, $prefixes]) {
            foreach ($prefixes as $p) {
                if ($rest === $p || str_starts_with($rest, $p.'/')) {
                    return $code;
                }
            }
        }

        return null;
    }

    public static function alwaysAllowed(string $path): bool
    {
        $rest = preg_replace('~^/?api/v1/internal/?~', '', $path);

        return in_array(explode('/', $rest)[0], self::ALWAYS, true);
    }

    /** Permisos de un rol propio: [sección => view|edit]. */
    public static function rolePermissions(string $role): array
    {
        if (! array_key_exists($role, self::$cache)) {
            $row = DB::connection('platform')->selectOne('select permissions from platform_roles where code = ?', [$role]);
            $perms = $row ? (array) json_decode($row->permissions, true) : [];
            self::$cache[$role] = array_filter($perms, fn ($v, $k) => isset(self::SECTIONS[$k]) && in_array($v, ['view', 'edit'], true), ARRAY_FILTER_USE_BOTH);
        }

        return self::$cache[$role];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Permisos efectivos para el menú y los botones del panel. */
    public static function permissionsFor(?User $user): array
    {
        if (! $user?->is_platform_staff) {
            return [];
        }
        $all = array_keys(self::SECTIONS);

        return match ($user->platform_role) {
            'owner' => array_fill_keys([...$all, 'team'], 'edit'),
            'support' => array_fill_keys($all, 'view'),
            default => self::rolePermissions((string) $user->platform_role),
        };
    }

    /** ¿Puede hacer lo reservado al Dueño en esta sección (publicar, activar, exportar)? Dueño o rol propio con «ver y cambiar». */
    public static function canManage(?User $user, string $section): bool
    {
        $role = (string) $user?->platform_role;

        return $role === 'owner' || (! self::isBase($role) && $role !== '' && self::customAllows($role, $section, 'edit'));
    }

    /** ¿Un rol propio puede hacer esto en esta sección? («edit» incluye «view»). */
    public static function customAllows(string $role, ?string $section, string $level): bool
    {
        if ($section === null) {
            return false;
        }
        $have = self::rolePermissions($role)[$section] ?? null;

        return $have === 'edit' || ($have === 'view' && $level === 'view');
    }
}
