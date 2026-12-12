<?php

namespace App\Modules\SUS\Services;

use App\Core\Auth\PlatformAccess;
use App\Core\Auth\Roles;
use App\Core\Http\ApiProblem;
use App\Modules\USR\Services\CustomRolesService;
use Illuminate\Support\Facades\DB;

/**
 * Roles base de las empresas (M-USR: el Dueño de la plataforma «define roles base y el catálogo de permisos»).
 * El Dueño elige los permisos predeterminados de cada rol base para TODAS las empresas; cada empresa los sigue
 * ajustando con sus roles personalizados (CustomRolesService), que nunca exceden su rol base.
 *
 * Reglas que no se pueden saltar desde aquí:
 *  - RN-USR-03: los permisos médicos sensibles solo en roles médicos (o en los de alcance propio, como el trabajador con sus resultados).
 *  - docs/05 §2: el auditor externo tiene «L» como máximo (ver y exportar), más los opcionales de su ficha.
 *  - El administrador de cuenta conserva lo de Usuarios y roles (si no, ninguna empresa podría administrar su gente).
 * Al quitar un permiso del rol base se quita también de los roles personalizados que derivan de él (siguen siendo subconjunto).
 * Cada cambio queda en la bitácora con su motivo.
 */
class RoleTemplatesService
{
    private const READ_ONLY_ACTIONS = ['read', 'export'];

    public function __construct(private readonly AccountsService $accounts) {}

    public function overview(): array
    {
        $p = DB::connection('platform');
        $roles = $p->select('select id, code, name, description, scope_level, is_medical from roles where account_id is null and deleted_at is null and code = any(?::text[])',
            ['{'.implode(',', Roles::DERIVABLE).'}']);
        $perms = [];
        foreach ($p->select('select rp.role_id, pe.code from role_permissions rp join permissions pe on pe.id = rp.permission_id and pe.deleted_at is null
                              where rp.account_id is null and rp.deleted_at is null') as $r) {
            $perms[$r->role_id][] = $r->code;
        }
        $order = array_flip(Roles::DERIVABLE);
        usort($roles, fn ($a, $b) => $order[$a->code] <=> $order[$b->code]);

        return [
            'roles' => array_map(fn ($r) => [
                'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'description' => $r->description, 'scope_level' => $r->scope_level,
                'is_medical' => (bool) $r->is_medical, 'permissions' => $perms[$r->id] ?? [], 'optional_permissions' => Roles::OPTIONAL_PERMISSIONS[$r->code] ?? [],
                'base_role_code' => $r->code, 'base_role_name' => $r->name, 'requires_mfa' => false, 'is_custom' => false, 'members' => 0,
            ], $roles),
            'modules' => app(CustomRolesService::class)->catalog(false),
            'actions' => CustomRolesService::ACTIONS,
            'can_edit' => auth()->user()?->platform_role === 'owner' || PlatformAccess::canManage(auth()->user(), 'catalogs'),
        ];
    }

    /** @return array{added: int, removed: int, custom_roles_trimmed: int} */
    public function update(string $code, array $wanted, string $reason, string $actor): array
    {
        $p = DB::connection('platform');
        $role = $p->selectOne('select id, code, name, scope_level, is_medical from roles where account_id is null and deleted_at is null and code = ?', [$code]);
        if (! $role || ! in_array($code, Roles::DERIVABLE, true)) {
            throw ApiProblem::notFound('Ese rol base no existe.');
        }
        $codes = array_values(array_unique(array_filter(array_map(fn ($c) => is_string($c) ? trim($c) : '', $wanted))));
        $rows = $p->select('select id, code, module_code, action, is_sensitive from permissions where deleted_at is null and code = any(?::text[])', ['{'.implode(',', $codes).'}']);
        $found = array_column($rows, null, 'code');
        if ($unknown = array_values(array_diff($codes, array_keys($found)))) {
            throw $this->invalid('Hay permisos que no existen: '.implode(', ', array_slice($unknown, 0, 5)).'.');
        }
        if ($codes === []) {
            throw $this->invalid('El rol necesita al menos un permiso.');
        }
        $current = array_column($p->select('select pe.code, pe.id from role_permissions rp join permissions pe on pe.id = rp.permission_id
                                              where rp.role_id = ? and rp.account_id is null and rp.deleted_at is null', [$role->id]), 'id', 'code');
        $added = array_values(array_diff($codes, array_keys($current)));
        $removed = array_values(array_diff(array_keys($current), $codes));

        $medical = array_values(array_filter($added, fn ($c) => Roles::isMedicalSensitive($found[$c]) && ! $role->is_medical && $role->scope_level !== 'own'));
        if ($medical) {
            throw $this->invalid('Los permisos con datos médicos sensibles solo van en un rol médico (Médico ocupacional o Personal de salud): '.implode(', ', array_slice($medical, 0, 5)).'.');
        }
        if ($code === 'external_auditor') {
            $extra = array_values(array_filter($added, fn ($c) => ! in_array($found[$c]->action, self::READ_ONLY_ACTIONS, true)));
            if ($extra) {
                throw $this->invalid('El auditor externo solo ve y exporta (docs/05 §2). Lo demás se da en un rol personalizado con los opcionales de su ficha: '.implode(', ', array_slice($extra, 0, 5)).'.');
            }
        }
        if ($code === 'account_admin' && ($lost = array_values(array_filter($removed, fn ($c) => str_starts_with($c, 'usr.'))))) {
            throw $this->invalid('El administrador de cuenta no puede perder lo de Usuarios y roles: '.implode(', ', array_slice($lost, 0, 5)).'.');
        }
        if ($added === [] && $removed === []) {
            return ['added' => 0, 'removed' => 0, 'custom_roles_trimmed' => 0];
        }

        $trimmed = 0;
        $p->transaction(function () use ($p, $role, $added, $removed, $found, $current, &$trimmed) {
            foreach ($added as $c) {
                $p->insert('insert into role_permissions (account_id, role_id, permission_id) values (null, ?, ?) on conflict do nothing', [$role->id, $found[$c]->id]);
            }
            if ($removed) {
                $ids = array_map(fn ($c) => $current[$c], $removed);
                $p->delete('delete from role_permissions where role_id = ? and account_id is null and permission_id = any(?::uuid[])', [$role->id, '{'.implode(',', $ids).'}']);
                $trimmed = $this->trimCustomRoles($role->code, $ids);
            }
        });
        $this->accounts->audit($actor, 'base_role_permissions_updated', 'roles', $role->id,
            ['role' => $role->code, 'role_name' => $role->name, 'added' => $added, 'removed' => $removed, 'custom_roles_trimmed' => $trimmed], $reason);

        return ['added' => count($added), 'removed' => count($removed), 'custom_roles_trimmed' => $trimmed];
    }

    /**
     * Quita los permisos retirados de los roles personalizados derivados (RN-USR-09: nunca exceden su base).
     * Se escribe como cada cuenta (RLS de role_permissions), igual que la pantalla de roles de la empresa.
     *
     * @param  list<string>  $permissionIds
     */
    private function trimCustomRoles(string $baseCode, array $permissionIds): int
    {
        $n = 0;
        foreach (DB::connection('platform')->select('select id from accounts where deleted_at is null') as $a) {
            $n += DB::transaction(function () use ($a, $baseCode, $permissionIds) {
                DB::select("select set_config('app.account_id', ?, true)", [$a->id]);

                return DB::delete('delete from role_permissions rp using roles r where rp.role_id = r.id and r.account_id = ? and r.base_role_code = ?
                                    and rp.permission_id = any(?::uuid[])', [$a->id, $baseCode, '{'.implode(',', $permissionIds).'}']);
            });
        }

        return $n;
    }

    private function invalid(string $msg): ApiProblem
    {
        return new ApiProblem(422, 'validation_failed', 'Revisa los permisos', $msg, ['errors' => ['permissions' => [$msg]]]);
    }
}
