<?php

namespace App\Modules\USR\Http\Controllers;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Auth\SupportPrivacy;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\USR\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Perfil, empresas y permisos del usuario (docs/08-api.md §2 y §3).
 */
class MeController extends Controller
{
    public function show(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /** Selector de empresa: membresías activas del usuario en todas sus empresas. */
    public function companies(): JsonResponse
    {
        // role.code es siempre el rol BASE (las pantallas deciden con él); un rol personalizado muestra su propio nombre.
        $rows = DB::select(
            "select company_id, company_name, ruc, m.role_code as custom_code, r.code as role_code, r.name as role_name, expires_at
               from app_my_memberships() m
               join roles r on r.code = split_part(m.role_code, ':', 1) and r.account_id is null
              order by company_name"
        );
        foreach ($rows as $r) {
            if ($r->custom_code !== $r->role_code) {
                $r->role_name = self::customRoleName($r->company_id, $r->custom_code) ?? $r->role_name;
            }
        }
        // M-CON RN-CON-01: empresas de una cuenta consultora o atendidas por una (el menú muestra «Panel de la consultora»).
        $consultancy = $rows === [] ? [] : array_flip(array_column(DB::connection('platform')->select(
            "select c.id from companies c join accounts a on a.id = c.account_id
              where c.id = any(?::uuid[]) and (a.account_type = 'consultancy' or c.managed_by_account_id is not null)",
            ['{'.implode(',', array_column($rows, 'company_id')).'}']), 'id'));

        return response()->json(['data' => array_map(fn ($r) => [
            'company_id' => $r->company_id,
            'name' => $r->company_name,
            'ruc' => trim($r->ruc),
            'role' => ['code' => $r->role_code, 'name' => $r->role_name] + ($r->custom_code !== $r->role_code ? ['custom_code' => $r->custom_code] : []),
            'expires_at' => $r->expires_at,
            'consultancy' => isset($consultancy[$r->company_id]),
        ], $rows)]);
    }

    /** Nombre de un rol personalizado de la cuenta de la empresa (los roles de cuenta solo se leen con la empresa fijada). */
    private static function customRoleName(string $companyId, string $code): ?string
    {
        return DB::transaction(function () use ($companyId, $code) {
            $previous = DB::selectOne("select current_setting('app.company_id', true) as v")->v ?? '';
            DB::select("select set_config('app.company_id', ?, true)", [$companyId]);
            try {
                return DB::selectOne('select r.name from roles r join companies c on c.account_id = r.account_id and c.id = ? where r.code = ? and r.deleted_at is null',
                    [$companyId, $code])?->name;
            } finally {
                DB::select("select set_config('app.company_id', ?, true)", [$previous]);
            }
        });
    }

    /**
     * Cambia la empresa activa. Valida la membresía; el cliente envía luego X-Company-Id.
     * Pendiente: invalidar el token médico cuando exista la re-autenticación.
     */
    public function switchCompany(Request $request): JsonResponse
    {
        $companyId = (string) $request->input('company_id');

        if (! Str::isUuid($companyId)) {
            throw new ApiProblem(422, 'validation_failed', 'Datos inválidos', null,
                ['errors' => ['company_id' => ['Elige una empresa válida.']]]);
        }

        $membership = DB::selectOne('select membership_id from app_my_memberships() where company_id = ?', [$companyId]);

        if ($membership === null) {
            throw ApiProblem::notFound('No tienes acceso a esta empresa.');
        }

        DB::transaction(function () use ($companyId, $membership) {
            DB::select("select set_config('app.company_id', ?, true)", [$companyId]);
            DB::update('update memberships set last_access_at = now() where id = ?', [$membership->membership_id]);
        });

        return response()->json(['company_id' => $companyId]);
    }

    /** Permisos efectivos en la empresa activa (requiere X-Company-Id). */
    public function permissions(): JsonResponse
    {
        $context = app(CompanyContext::class);

        return response()->json([
            'company_id' => $context->companyId,
            'role_code' => $context->roleCode,
            'custom_role_code' => $context->customRoleCode,
            'data' => Permissions::effective(),
        ]);
    }

    /**
     * Módulos para el menú (docs/07-pantallas-y-ux.md §2 y §3.7):
     *  - mode: enabled / read_only / locked / disabled_by_company (feature_flags de la empresa)
     *  - required_plan: plan más bajo que hoy lo incluye (según plan_modules), o '+' si es complemento
     *  - role_can_use: el rol (base o personalizado) puede ver el módulo: tiene un permiso de lectura (si no, no se muestra)
     *    y el módulo está entre los permitidos a la membresía (allowed_modules, auditor externo)
     */
    public function modules(): JsonResponse
    {
        return response()->json(['data' => self::moduleRows()]);
    }

    /** Módulos con su estado en la empresa activa y si el rol los puede usar (también lo usa la búsqueda global). */
    public static function moduleRows(): array
    {
        $context = app(CompanyContext::class);
        // M-AUI RN-AUI-08: con módulos permitidos en la membresía, los demás no se muestran (role_can_use = false).
        $allowed = Scope::modules();

        $rows = DB::select(
            "select trim(m.code) as code, m.number, m.name, m.solves, m.group_number, m.plan_code,
                    -- M-VTA RN-VTA-21: la venta desactivada por la empresa se muestra en solo lectura (FeatureGate::READ_ONLY_WHEN_DISABLED).
                    case when f.mode = 'disabled_by_company' and trim(m.code) = 'VTA' then 'read_only' else coalesce(f.mode, 'locked') end as mode,
                    coalesce((select p.code from plan_modules pm join plans p on p.id = pm.plan_id
                               where pm.module_code = m.code and p.code in ('E', 'P', 'C')
                               order by p.sort_order limit 1), m.plan_code) as required_plan,
                    case when (select is_support_session from memberships where id = ?)
                         -- Sesión de soporte: ve (solo lectura) los módulos de la empresa, nunca los médicos.
                         then m.code <> all(?::text[]) and coalesce(f.mode, 'locked') in ('enabled', 'read_only')
                         -- Rol base o personalizado: el módulo se muestra solo si el rol puede verlo (permiso de lectura).
                         else exists (select 1 from memberships ms
                                        join role_permissions rp on rp.role_id = ms.role_id
                                        join permissions pe on pe.id = rp.permission_id and pe.deleted_at is null
                                       where ms.id = ? and pe.module_code = m.code and pe.action in ('read', 'read_sensitive')) end as role_can_use
               from modules m
               left join feature_flags f on f.module_code = m.code and f.deleted_at is null
              where m.deleted_at is null and m.plan_code <> 'I'
              order by m.group_number, m.number",
            [$context->membershipId, '{'.implode(',', SupportPrivacy::MODULES).'}', $context->membershipId]
        );
        if ($allowed !== null) {
            foreach ($rows as $r) {
                $r->role_can_use = $r->role_can_use && in_array($r->code, $allowed, true);
            }
        }

        return $rows;
    }
}
