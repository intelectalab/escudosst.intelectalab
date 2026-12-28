<?php

namespace App\Core\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Permisos del equipo de la plataforma por sección del panel (/internal/*). El menú, el servidor, el buscador, la campana y
 * los correos al equipo preguntan aquí.
 *  - Dueño (owner): todo. Lo de OWNER_ONLY (claves, ajustes del sitio, textos legales, logo y CRM) y el equipo son solo suyos.
 *  - Soporte (support): SUPPORT; en el sitio web, solo las pantallas de SUPPORT_SITE_READS y los cambios de SUPPORT_SITE_WRITES.
 *  - Roles propios (platform_roles): por sección, «view» (ver) o «edit» (ver y cambiar, que incluye publicar y exportar).
 */
final class PlatformAccess
{
    /** Secciones del panel: código => [nombre en pantalla, prefijos de ruta bajo /api/v1/internal]. Las del sitio web van en SITE_RULES. */
    public const SECTIONS = [
        'accounts' => ['Cuentas y suscripciones', ['accounts', 'subscriptions', 'companies']],
        'billing' => ['Facturación y pagos de cotizaciones', ['billing', 'reports/invoices.xlsx']],
        'metrics' => ['Métricas', ['metrics', 'reports/accounts.xlsx']],
        'tickets' => ['Consultas de empresas', ['support-tickets']],
        'support_access' => ['Accesos de soporte', ['support-access']],
        'plans' => ['Planes y módulos', ['plans', 'addons']],
        'catalogs' => ['Catálogos globales', ['catalogs']],
        'providers' => ['Proveedores y claves', ['providers', 'aula']],
        'assistant' => ['Asistente IA', ['assistant']],
        'site_sales' => ['Sitio web: ventas (solicitudes, cotizaciones, agenda, interesados y partners)', []],
        'site_content' => ['Sitio web: contenido (portada, páginas, casos, recursos, campañas y boletín)', []],
        'site_care' => ['Sitio web: atención (reclamos, ayuda, chatbot y estado del servicio)', []],
        'site_settings' => ['Sitio web: ajustes', []],
        'audit' => ['Bitácora de auditoría', ['audit']],
        'health' => ['Salud del sistema', ['health', 'backups']],
    ];

    /** Solo del Dueño: no se pueden dar a un rol propio. */
    public const OWNER_ONLY = ['providers', 'site_settings'];

    /**
     * Sección de cada ruta bajo «site/»: la primera que coincide manda. [patrón, ¿solo lecturas? (true), ¿solo cambios? (false)
     * o ambas (null), secciones]; con dos secciones basta tener una.
     */
    private const SITE_RULES = [
        ['settings/home-video', null, ['site_content']],
        ['settings', true, ['site_settings', 'site_content']],   // la pantalla del video de portada los lee
        ['settings|assets|menu|legal|crm|subprocessors|seo|redirects|reports/cookie-consents|reports/links', null, ['site_settings']],
        ['quotes/settings', false, ['site_settings']],
        ['quotes/[^/]+/(confirm-payment|reject-evidence)', null, ['billing']],   // confirmar el pago crea la cuenta
        ['quotes', false, ['site_sales']],
        ['quotes', true, ['site_sales', 'billing']],
        ['requests/[^/]+/convert', null, ['accounts']],   // crea una cuenta
        ['requests|leads|demos|partners', null, ['site_sales']],
        ['help|media', null, ['site_content', 'site_care']],
        ['complaints|chatbot|trust-status|status-components|status-incidents', null, ['site_care']],
        ['', null, ['site_content']],
    ];

    /** Lo que ve el rol base Soporte. */
    private const SUPPORT = ['accounts' => 'view', 'tickets' => 'edit', 'support_access' => 'edit', 'site_sales' => 'view', 'site_content' => 'view', 'site_care' => 'view', 'health' => 'view'];

    /** Del sitio web, Soporte solo abre lo que atiende o prepara (sus solicitudes, demos e interesados: el filtro va en cada consulta). */
    private const SUPPORT_SITE_READS = '~^site/(requests|leads|demos|complaints|help|chatbot|trust-status|status-incidents|testimonials|success-stories|product-updates|webinars|media)(/|$)~';

    /**
     * docs/05 §4.11 y §4.10: lo único que Soporte cambia en Sitio web (PS «G»): sus demos y solicitudes asignadas, interesados
     * asignados, cargar testimonios y casos para aprobación, redactar ayuda, incidentes de estado e intenciones del chatbot,
     * subir medios, novedades y webinars, y anotar reclamos (no responde, no prorroga ni cierra). Lo demás lo hace el Dueño.
     */
    private const SUPPORT_SITE_WRITES = [
        ['PATCH', '~^site/requests/[^/]+$~'], ['PATCH', '~^site/leads/[^/]+$~'],
        ['PUT', '~^site/demos/my-availability$~'], ['POST', '~^site/demos/my-blackouts$~'], ['POST', '~^site/demos/meetings/[^/]+/[^/]+$~'],
        ['POST', '~^site/testimonials$~'], ['POST', '~^site/success-stories$~'], ['POST', '~^site/media$~'],
        ['POST', '~^site/help/articles$~'], ['PATCH', '~^site/help/articles/[^/]+$~'],
        ['POST', '~^site/status-incidents$~'], ['PATCH', '~^site/status-incidents/[^/]+$~'], ['POST', '~^site/status-incidents/[^/]+/updates$~'],
        ['POST', '~^site/chatbot/intents(/test)?$~'], ['PATCH', '~^site/chatbot/intents/[^/]+$~'],
        ['POST', '~^site/product-updates$~'], ['PUT', '~^site/product-updates/[^/]+$~'],
        ['POST', '~^site/webinars$~'], ['PUT', '~^site/webinars/[^/]+$~'], ['POST', '~^site/webinars/registrations/[^/]+/[^/]+$~'],
        ['POST', '~^site/complaints/[^/]+/actions$~', 'note'],
    ];

    /** ¿Soporte puede hacer esto? Lo reservado al Dueño lo frena además «platform.owner». */
    public static function supportAllows(string $method, string $path, ?string $action): bool
    {
        $rest = self::rest($path);
        $read = self::isRead($method);
        if (! str_starts_with($rest, 'site/')) {
            foreach (self::sectionsOf($path, $method) as $section) {
                $have = self::SUPPORT[$section] ?? null;
                if ($have === 'edit' || ($have === 'view' && $read)) {
                    return true;
                }
            }

            return false;
        }
        if ($read) {
            return (bool) preg_match(self::SUPPORT_SITE_READS, $rest);
        }
        foreach (self::SUPPORT_SITE_WRITES as $rule) {
            if ($rule[0] === $method && preg_match($rule[1], $rest) && (! isset($rule[2]) || $action === $rule[2])) {
                return true;
            }
        }

        return false;
    }

    public static function isRead(string $method): bool
    {
        return in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    private static function rest(string $path): string
    {
        return (string) preg_replace('~^/?api/v1/internal/?~', '', $path);
    }

    /** Lo que cualquier persona del equipo puede usar: la campana, el inicio y el buscador del panel (cada uno solo trae lo de sus secciones). */
    private const ALWAYS = ['notifications', 'home', 'search'];

    /** Roles base de docs/05: no se editan ni se borran. */
    public const BASE_ROLES = ['owner', 'support'];

    private static array $cache = [];

    public static function isBase(?string $role): bool
    {
        return in_array($role, self::BASE_ROLES, true);
    }

    /**
     * Secciones que abren una ruta del panel («api/v1/internal/accounts/…» → accounts): con tener una basta. Vacío si no es una
     * sección con permisos (el equipo y los primeros pasos: solo el Dueño).
     *
     * @return list<string>
     */
    public static function sectionsOf(string $path, string $method): array
    {
        $rest = self::rest($path);
        $read = self::isRead($method);
        if (str_starts_with($rest, 'site/')) {
            foreach (self::SITE_RULES as [$pattern, $only, $sections]) {
                if (($only === null || $only === $read) && ($pattern === '' || preg_match('~^site/('.$pattern.')(/|$)~', $rest))) {
                    return $sections;
                }
            }
        }
        // Crear una cuenta o editar un plan lee dos parámetros (descuento anual y umbral del comité).
        if ($read && $rest === 'catalogs/legal-parameters') {
            return ['catalogs', 'plans', 'accounts'];
        }
        foreach (self::SECTIONS as $code => [, $prefixes]) {
            foreach ($prefixes as $p) {
                if ($rest === $p || str_starts_with($rest, $p.'/')) {
                    return [$code];
                }
            }
        }

        return [];
    }

    public static function alwaysAllowed(string $path): bool
    {
        return in_array(explode('/', self::rest($path))[0], self::ALWAYS, true);
    }

    /** Permisos de un rol propio: [sección => view|edit]. */
    public static function rolePermissions(string $role): array
    {
        if (! array_key_exists($role, self::$cache)) {
            $row = DB::connection('platform')->selectOne('select permissions from platform_roles where code = ?', [$role]);
            $perms = $row ? (array) json_decode($row->permissions, true) : [];
            self::$cache[$role] = array_filter($perms, fn ($v, $k) => isset(self::SECTIONS[$k]) && ! in_array($k, self::OWNER_ONLY, true) && in_array($v, ['view', 'edit'], true), ARRAY_FILTER_USE_BOTH);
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

        return match ($user->platform_role) {
            'owner' => array_fill_keys([...array_keys(self::SECTIONS), 'team'], 'edit'),
            'support' => self::SUPPORT,
            default => self::rolePermissions((string) $user->platform_role),
        };
    }

    /** ¿Puede hacer lo reservado al Dueño en esta sección (publicar, activar, exportar)? Dueño o rol propio con «ver y cambiar». */
    public static function canManage(?User $user, string $section): bool
    {
        $role = (string) $user?->platform_role;

        return $role === 'owner' || (! self::isBase($role) && $role !== '' && self::customAllows($role, [$section], 'edit'));
    }

    /** ¿Puede verla? («edit» incluye «view»). */
    public static function canView(?User $user, string $section): bool
    {
        return isset(self::permissionsFor($user)[$section]);
    }

    /**
     * ¿Un rol propio puede hacer esto en alguna de estas secciones? («edit» incluye «view»).
     *
     * @param  list<string>  $sections
     */
    public static function customAllows(string $role, array $sections, string $level): bool
    {
        $have = array_intersect_key(self::rolePermissions($role), array_flip($sections));

        return in_array('edit', $have, true) || ($level === 'view' && $have !== []);
    }

    /**
     * Personas activas que atienden una sección: los Dueños y quien tenga un rol propio con «ver y cambiar» en ella. Para
     * los correos al equipo.
     *
     * @return list<object{id: string, email: string, full_name: string, platform_role: string}>
     */
    public static function attending(string $section): array
    {
        self::flush();   // el proceso de tareas vive mucho tiempo: los roles pudieron cambiar

        return array_values(array_filter(self::staff(), fn ($u) => $u->platform_role === 'owner'
            || (! self::isBase($u->platform_role) && self::customAllows($u->platform_role, [$section], 'edit'))));
    }

    /** Equipo activo que puede abrir una sección (para elegir responsable). */
    public static function staffWith(string $section): array
    {
        return array_values(array_filter(self::staff(), fn ($u) => match ($u->platform_role) {
            'owner' => true,
            'support' => isset(self::SUPPORT[$section]),
            default => self::customAllows((string) $u->platform_role, [$section], 'view'),
        }));
    }

    private static function staff(): array
    {
        return DB::connection('platform')->select("select id, full_name, email, platform_role from users where is_platform_staff and status = 'active' and deleted_at is null order by full_name");
    }

    /**
     * A quién escribe el sistema: el correo configurado en Sitio web › Contacto (el primero que haya) o, si no hay, quien atiende
     * la sección.
     *
     * @param  list<string|null>  $configured
     * @return list<string>
     */
    public static function mailTo(array $configured, string $section): array
    {
        $first = array_values(array_filter(array_map(fn ($m) => trim((string) $m), $configured)))[0] ?? null;

        return $first ? [$first] : array_values(array_unique(array_column(self::attending($section), 'email')));
    }
}
