<?php

namespace App\Core\Support;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Separación de funciones: varias aprobaciones las hace «otra persona» (Ley 29783: el empleador aprueba, el comité
 * revisa). En una empresa que solo tiene un usuario con ese permiso, el mensaje explica cómo resolverlo: invitar a
 * Gerencia o a un miembro del comité como usuario (puede ser solo para aprobar).
 */
final class Approvers
{
    /** ¿Hay otra persona activa en la empresa con este permiso? */
    public static function someoneElse(string $permission): bool
    {
        return (bool) DB::selectOne(
            "select 1 as ok from memberships m
               join role_permissions rp on rp.role_id = m.role_id and rp.deleted_at is null
               join permissions p on p.id = rp.permission_id and p.code = ?
              where m.company_id = ? and m.user_id <> ? and m.status = 'active' and m.deleted_at is null limit 1",
            [$permission, app(CompanyContext::class)->companyId, (string) auth()->id()]
        );
    }

    /**
     * Otras personas activas de la empresa con este permiso (hasta tres nombres).
     *
     * @return list<string>
     */
    public static function names(string $permission): array
    {
        return array_column(DB::select(
            "select distinct u.full_name from memberships m
               join role_permissions rp on rp.role_id = m.role_id and rp.deleted_at is null
               join permissions p on p.id = rp.permission_id and p.code = ?
               join users u on u.id = m.user_id and u.deleted_at is null
              where m.company_id = ? and m.user_id <> ? and m.status = 'active' and m.deleted_at is null order by u.full_name limit 3",
            [$permission, app(CompanyContext::class)->companyId, (string) auth()->id()]
        ), 'full_name');
    }

    /**
     * Nadie da el visto bueno a lo que él mismo preparó. Si otra persona de la empresa puede hacerlo, se le pide a ella. Si es
     * la única con el permiso (empresa pequeña), puede hacerlo escribiendo el motivo («sole_reason»), que queda en la bitácora
     * y en el historial del registro. La pantalla pide el motivo sola al recibir «sole_reason_required» (frontend/lib/api.ts).
     *
     * @param  array<int, ?string>  $authors  quienes lo prepararon
     */
    public static function secondPerson(string $permission, array $authors, string $what, string $module, string $table, string $id): void
    {
        $me = (string) auth()->id();
        if ($me === '' || ! in_array($me, array_map('strval', array_filter($authors)), true)) {
            return;
        }
        $names = self::names($permission);
        if ($names !== []) {
            throw new ApiProblem(409, 'second_person', 'Lo aprueba otra persona', "{$what}: por seguridad, le da el visto bueno otra persona. Puede hacerlo: ".implode(', ', $names).'.');
        }
        $reason = trim((string) request()->input('sole_reason'));
        if (mb_strlen($reason) < 10) {
            throw new ApiProblem(409, 'sole_reason_required', 'Hoy solo tú puedes aprobarlo',
                "{$what} y nadie más en tu empresa tiene ese permiso. Puedes continuar si escribes el motivo (10 letras o más): quedará en el historial con tu nombre. Lo recomendable es dar ese permiso a otra persona en Configuración › Usuarios, roles y permisos.");
        }
        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
             values (?, ?, ?, 'user', 'approve', ?, ?, ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, $me, $ctx->roleCode, $module, $table, $id, json_encode(['sole_reason' => mb_substr($reason, 0, 500)], JSON_UNESCAPED_UNICODE),
                request()->ip(), mb_substr((string) request()->userAgent(), 0, 300)]
        );
    }

    /** Texto para agregar al mensaje cuando nadie más puede aprobar. */
    public static function hint(string $permission): string
    {
        return self::someoneElse($permission) ? ''
            : ' Hoy nadie más en tu empresa tiene ese permiso: invita a Gerencia o a un miembro del comité en Configuración › Usuarios, roles y permisos (puede tener un usuario solo para aprobar).';
    }
}
