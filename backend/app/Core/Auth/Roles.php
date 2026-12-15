<?php

namespace App\Core\Auth;

/**
 * Roles base y personalizados (M-USR RN-USR-09, docs/05).
 *
 * Un rol personalizado pertenece a una cuenta (roles.account_id), deriva de un rol base (roles.base_role_code) y su
 * código es «<rol base>:<nombre corto>» (p. ej. «hr:asistente-rrhh»). Las reglas de negocio comparan siempre el código
 * del rol BASE (CompanyContext->roleCode): un rol personalizado se comporta como su rol base, recortado a sus permisos.
 */
final class Roles
{
    /** Los 17 roles base del sistema (account_id NULL). */
    public const BASE = ['platform_owner', 'platform_support', 'account_admin', 'consultant', 'sst_manager', 'sst_supervisor', 'committee_member',
        'management', 'area_lead', 'occupational_doctor', 'health_staff', 'hr', 'trainer', 'external_learner', 'worker', 'contractor_admin', 'external_auditor'];

    /** Roles base de los que una empresa puede derivar roles personalizados (los de la plataforma no). */
    public const DERIVABLE = ['account_admin', 'consultant', 'sst_manager', 'sst_supervisor', 'committee_member', 'management', 'area_lead',
        'occupational_doctor', 'health_staff', 'hr', 'trainer', 'external_learner', 'worker', 'contractor_admin', 'external_auditor'];

    /**
     * Permisos que la ficha del módulo da al rol solo «si se habilita» y que docs/05 §3-§4 no le da por defecto: el rol base
     * no los trae, pero el administrador de la cuenta puede sumarlos en un rol personalizado derivado de ese rol
     * (App\Modules\USR\Services\CustomRolesService). Así decide la empresa, rol por rol.
     *  - worker: M-OBS («puede observar a pares si se habilita») y M-EQE (reporta un equipo dañado escaneando su QR).
     *  - external_auditor: M-AUI (ejecuta la auditoría asignada y registra hallazgos); docs/05 §2 lo deja en lectura.
     */
    public const OPTIONAL_PERMISSIONS = [
        'worker' => ['obs.behavior_observations.read', 'obs.behavior_observations.create', 'obs.behavior_observation_items.read', 'obs.behavior_observation_items.create',
            'eqe.emergency_equipment.read', 'eqe.equipment_checks.read', 'eqe.equipment_checks.create'],
        'external_auditor' => ['aui.audit_checklist_items.update', 'aui.audit_findings.create'],
    ];

    /**
     * Opcionales del rol base: los de OPTIONAL_PERMISSIONS más los que docs/05 §3 daba y la ficha del módulo no
     * (decisión del 15/12/2026, resources/registry/ficha_role_permissions.json «quitar»). Por si una empresa los necesita,
     * su administrador de cuenta puede devolverlos en un rol propio derivado de ese rol base.
     *
     * @return list<string>
     */
    public static function optional(string $baseCode): array
    {
        static $ficha = null;
        $ficha ??= json_decode((string) @file_get_contents(resource_path('registry/ficha_role_permissions.json')), true)['quitar'] ?? [];

        return array_values(array_unique([...(self::OPTIONAL_PERMISSIONS[$baseCode] ?? []), ...($ficha[$baseCode] ?? [])]));
    }

    /** Módulos cuyos permisos sensibles son datos de salud (RN-USR-03): solo en roles derivados de un rol médico. */
    public const MEDICAL_MODULES = ['EMO', 'VMD', 'DES', 'PSI', 'VUL'];

    public const SEPARATOR = ':';

    /** Código del rol base de un código de rol (el mismo si ya es base). */
    public static function base(string $code): string
    {
        $base = explode(self::SEPARATOR, $code, 2)[0];

        return in_array($base, self::BASE, true) ? $base : $code;
    }

    public static function isCustom(string $code): bool
    {
        return str_contains($code, self::SEPARATOR) && self::base($code) !== $code;
    }

    /** Permiso médico sensible: is_sensitive o «read_sensitive» de un módulo de salud. */
    public static function isMedicalSensitive(object $permission): bool
    {
        return in_array(trim((string) $permission->module_code), self::MEDICAL_MODULES, true)
            && ((bool) $permission->is_sensitive || $permission->action === 'read_sensitive');
    }
}
