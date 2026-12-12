<?php

namespace App\Core\Auth;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cuando una persona no puede hacer algo (403), el mensaje dice qué rol sí lo hace, para que se entienda que es una
 * acción reservada a otro rol (docs/05) y no una falla del sistema: «Esto lo hace el rol «Jefe SST» o «Supervisor SST».
 * Tu rol es «Administrador de cuenta».»
 *
 * El permiso se toma del que se negó (RequirePermission, RecordsService) o, si no se conoce, del módulo de la ruta:
 * los roles que ven (GET) o que registran y editan (otros métodos) en ese módulo. Solo roles base de la plataforma.
 */
final class RoleHint
{
    /** Permiso negado en este pedido (lo fija quien conoce el código exacto). */
    private static ?string $denied = null;

    /** Mensajes que hablan de otra cosa (no es tuyo, otro dispositivo...): no se les agrega el rol. */
    private const SKIP = ['no es tuyo', 'no es tuya', 'otra persona', 'Mis cursos', 'no está vinculado', 'catálogo general', 'vencid', 'Soporte prepara',
        'equipo de EscudoSST', 'plan Consultora', 'empresa contratista', 'complemento', 'Dueño'];

    /** Si el mensaje ya dice quién lo hace, no se repite. */
    private const NAMES_ROLE = ['Comité', 'comité', 'gerencia', 'Gerencia', 'médico', 'Médico', 'Supervisor SST', 'Jefe SST', 'administrador de la cuenta', 'Solo el ', 'Solo la '];

    public static function deny(string $permission): ApiProblem
    {
        self::$denied = $permission;

        return ApiProblem::forbidden();
    }

    public static function remember(string $permission): void
    {
        self::$denied = $permission;
    }

    public static function reset(): void
    {
        self::$denied = null;
    }

    /** Agrega al 403 de una empresa qué rol hace la acción. Devuelve el mismo problema si no aplica. */
    public static function enrich(ApiProblem $e, Request $request): ApiProblem
    {
        $permission = self::$denied;
        self::$denied = null;
        if ($e->status !== 403 || $e->type !== 'forbidden' || ! app()->bound(CompanyContext::class) || isset($e->extra['allowed_roles'])
            || str_starts_with($request->path(), 'api/v1/internal') || str_starts_with($request->path(), 'api/v1/webhooks')) {
            return $e;
        }
        $detail = (string) $e->detail;
        foreach ([...self::SKIP, ...self::NAMES_ROLE] as $s) {
            if (str_contains($detail, $s)) {
                return $e;
            }
        }
        try {
            $ctx = app(CompanyContext::class);
            [$roles, $what] = $permission !== null ? [self::rolesFor([$permission]), self::verb($permission)] : self::fromRoute($request);
            $roles = array_values(array_filter($roles, fn ($r) => $r['code'] !== $ctx->roleCode));
            $mine = DB::selectOne('select name from roles where account_id is null and code = ?', [$ctx->roleCode])?->name ?? $ctx->roleCode;
        } catch (\Throwable) {
            return $e;
        }
        if ($roles === []) {
            $hint = 'Ningún rol de la empresa tiene esta acción por defecto: es un dato protegido o lo hace el sistema.';
        } else {
            $names = array_map(fn ($r) => '«'.$r['name'].'»', array_slice($roles, 0, 4));
            $list = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' o '.end($names) : $names[0];
            $hint = ($what ?? 'Esta acción la hace').' el rol '.$list.(count($roles) > 4 ? ', entre otros' : '').'. Tu rol es «'.$mine.'»'
                .($ctx->roleCode === 'account_admin'
                    ? ': si necesitas hacerlo, invita a una persona con ese rol en Configuración › Usuarios y roles.'
                    : ': pídeselo a esa persona o al administrador de la cuenta.');
        }
        $base = $detail === '' || $detail === 'No tienes permiso para realizar esta acción.'
            ? 'Tu rol no tiene permiso para esta acción.' : rtrim($detail);

        return new ApiProblem(403, 'forbidden', $e->title, $base.' '.$hint, $e->extra + [
            'allowed_roles' => array_column($roles, 'name'), 'your_role' => $mine,
        ]);
    }

    /**
     * Roles base que tienen alguno de los permisos, en el orden de docs/05.
     *
     * @param  list<string>  $codes
     * @return list<array{code: string, name: string}>
     */
    public static function rolesFor(array $codes): array
    {
        $rows = DB::select('select distinct r.code, r.name from role_permissions rp join roles r on r.id = rp.role_id and r.account_id is null and r.deleted_at is null
                              join permissions p on p.id = rp.permission_id and p.deleted_at is null
                             where rp.deleted_at is null and p.code = any(?::text[])', ['{'.implode(',', $codes).'}']);
        $order = array_flip(Roles::DERIVABLE);
        $out = array_map(fn ($r) => ['code' => $r->code, 'name' => $r->name], array_filter($rows, fn ($r) => isset($order[$r->code])));
        usort($out, fn ($a, $b) => $order[$a['code']] <=> $order[$b['code']]);

        return array_values($out);
    }

    /** @return array{0: list<array{code: string, name: string}>, 1: ?string} */
    private static function fromRoute(Request $request): array
    {
        $parts = explode('/', trim(preg_replace('#^api/v1/#', '', $request->path()), '/'));
        $write = ! in_array($request->method(), ['GET', 'HEAD'], true);
        if (($parts[0] ?? '') === 'records' && isset($parts[1], $parts[2])) {
            $action = ! $write ? 'read' : ($request->method() === 'POST' ? 'create' : ($request->method() === 'DELETE' ? 'delete' : 'update'));

            $code = strtolower($parts[1]).'.'.$parts[2].'.'.$action;

            return [self::rolesFor([$code]), self::verb($code)];
        }
        $module = strtoupper($parts[0] ?? '');
        if (! preg_match('/^[A-Z0-9]{2,4}$/', $module) || ! DB::selectOne('select 1 as ok from modules where code = ? and deleted_at is null', [$module])) {
            return [[], null];
        }
        $codes = array_column(DB::select('select code from permissions where module_code = ? and deleted_at is null and action = any(?::text[])',
            [$module, $write ? '{create,update,approve,manage}' : '{read}']), 'code');

        return [self::rolesFor($codes), $write ? 'Esto lo registra o cambia' : 'Esto lo ve'];
    }

    /** Cómo se nombra la acción en el mensaje («Esto lo ve el rol…», «Esto lo aprueba el rol…»). */
    private static function verb(string $permission): string
    {
        return match (substr($permission, strrpos($permission, '.') + 1)) {
            'read', 'read_sensitive', 'export', 'track' => 'Esto lo ve',
            'create' => 'Esto lo registra',
            'update' => 'Esto lo cambia',
            'delete' => 'Esto lo elimina',
            'approve' => 'Esto lo aprueba',
            'sign' => 'Esto lo firma',
            'publish' => 'Esto lo publica',
            'close' => 'Esto lo cierra',
            'verify' => 'Esto lo verifica',
            default => 'Esta acción la hace',
        };
    }
}
