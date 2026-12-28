<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Roles del equipo de la plataforma: «Sitio web» se divide en ventas, contenido y atención (los ajustes son solo del Dueño) y las
 * claves de los proveedores dejan de poder darse a otro rol. Cobranzas, Contenido web y Ventas pasan a su reparto nuevo si nadie
 * los cambió; un rol creado a mano conserva su nivel en las tres partes del sitio. Nadie cambia de rol.
 */
return new class extends Migration
{
    /** código => [permisos de antes, permisos de ahora, descripción de antes, descripción de ahora]. */
    private const ROLES = [
        'billing' => ['{"accounts": "edit", "billing": "edit", "metrics": "view", "plans": "view", "audit": "view"}',
            '{"accounts": "edit", "billing": "edit", "metrics": "view", "plans": "view"}',
            'Registra pagos, cambia planes y complementos y ve la facturación y las métricas.',
            'Registra pagos, confirma los de las cotizaciones y cambia el plan de las empresas; ve métricas y planes.'],
        'web_content' => ['{"site": "edit", "assistant": "view"}', '{"site_content": "edit"}',
            'Redacta y publica el contenido del sitio web y atiende sus bandejas.',
            'Redacta y publica el contenido del sitio web: portada, páginas, casos, recursos, ayuda, campañas y boletín.'],
        'sales' => ['{"site": "edit", "accounts": "view", "plans": "view", "metrics": "view", "tickets": "view"}',
            '{"accounts": "view", "plans": "view", "site_sales": "edit"}',
            'Atiende solicitudes, demos y cotizaciones del sitio; ve cuentas, planes y métricas.',
            'Atiende solicitudes, demos, interesados y partners y prepara cotizaciones; ve cuentas y planes.'],
    ];

    private const SUPPORT = ['Atiende consultas, solicitudes y reclamos; prepara contenido. Ve cuentas, métricas y bitácora. No publica, no exporta ni cambia planes, cobros o claves.',
        'Atiende consultas y lo que tiene asignado del sitio; anota reclamos y prepara contenido. Ve cuentas y salud del sistema. No publica, no exporta ni cambia planes, cobros o claves.'];

    public function up(): void
    {
        $this->open(function () {
            foreach (self::ROLES as $code => [$was, $now, $textWas, $text]) {
                DB::update('update platform_roles set permissions = ?::jsonb, description = case when description = ? then ? else description end, updated_at = now() where code = ? and permissions = ?::jsonb',
                    [$now, $textWas, $text, $code, $was]);
            }
            DB::update("update platform_roles set description = ? where code = 'support' and description = ?", [self::SUPPORT[1], self::SUPPORT[0]]);
            DB::update("update platform_roles set updated_at = now(), permissions = (permissions - 'site' - 'providers')
                || case when jsonb_exists(permissions, 'site') then jsonb_build_object('site_sales', permissions->'site', 'site_content', permissions->'site', 'site_care', permissions->'site') else '{}'::jsonb end
              where jsonb_exists_any(permissions, array['site', 'providers'])");
        });
    }

    public function down(): void
    {
        $this->open(function () {
            foreach (self::ROLES as $code => [$was, $now, $textWas, $text]) {
                DB::update('update platform_roles set permissions = ?::jsonb, description = case when description = ? then ? else description end where code = ? and permissions = ?::jsonb',
                    [$was, $text, $textWas, $code, $now]);
            }
            DB::update("update platform_roles set description = ? where code = 'support' and description = ?", [self::SUPPORT[0], self::SUPPORT[1]]);
            DB::update("update platform_roles set permissions = (permissions - 'site_sales' - 'site_content' - 'site_care')
                || jsonb_build_object('site', case when '\"edit\"'::jsonb in (permissions->'site_sales', permissions->'site_content', permissions->'site_care') then 'edit' else 'view' end)
              where jsonb_exists_any(permissions, array['site_sales', 'site_content', 'site_care'])");
        });
    }

    /** La tabla obliga la seguridad por filas también a su dueño: se abre solo durante el cambio. */
    private function open(callable $fn): void
    {
        DB::statement('ALTER TABLE platform_roles NO FORCE ROW LEVEL SECURITY');
        $fn();
        DB::statement('ALTER TABLE platform_roles FORCE ROW LEVEL SECURITY');
    }
};
