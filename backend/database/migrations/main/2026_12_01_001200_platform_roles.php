<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Roles del equipo de la plataforma (Panel › Equipo de la plataforma › Roles). Además de los dos roles base de docs/05
 * (Dueño y Soporte, fijos), el Dueño puede crear roles propios eligiendo, por cada sección del panel, «Sin acceso»,
 * «Ver» o «Ver y cambiar» (permissions: {"accounts": "edit", "metrics": "view", ...}). users.platform_role guarda el
 * código del rol. Se dejan tres roles de ejemplo (Cobranzas, Contenido web y Ventas) que el Dueño puede cambiar o borrar.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS platform_roles (
              code text PRIMARY KEY CHECK (code ~ '^[a-z][a-z0-9_]{1,39}$'),
              name text NOT NULL CHECK (length(trim(name)) BETWEEN 2 AND 60),
              description text,
              permissions jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(permissions) = 'object'),
              is_system boolean NOT NULL DEFAULT false,
              created_at timestamptz NOT NULL DEFAULT now(),
              created_by uuid REFERENCES users (id),
              updated_at timestamptz NOT NULL DEFAULT now(),
              updated_by uuid REFERENCES users (id)
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS uq_platform_roles_name ON platform_roles (lower(name))');
        DB::statement("COMMENT ON TABLE platform_roles IS '[SUS] Roles del equipo de la plataforma: Dueño y Soporte (base) y roles propios con permisos por sección del panel (ver o ver y cambiar)'");
        // En una base nueva (schema_main.sql) la tabla ya viene con RLS forzado: el dueño no podría insertar. Se suspende
        // solo durante la carga; más abajo se vuelve a forzar.
        DB::statement('ALTER TABLE platform_roles NO FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            INSERT INTO platform_roles (code, name, description, permissions, is_system) VALUES
              ('owner', 'Dueño de la plataforma', 'Todo el panel: aprueba, publica, exporta, cambia claves y administra el equipo.', '{}', true),
              ('support', 'Soporte de la plataforma', 'Atiende consultas, solicitudes y reclamos; prepara contenido. Ve cuentas, métricas y bitácora. No publica, no exporta ni cambia planes, cobros o claves.', '{}', true),
              ('billing', 'Cobranzas', 'Registra pagos, cambia planes y complementos y ve la facturación y las métricas.',
                '{"accounts": "edit", "billing": "edit", "metrics": "view", "plans": "view", "audit": "view"}', false),
              ('web_content', 'Contenido web', 'Redacta y publica el contenido del sitio web y atiende sus bandejas.',
                '{"site": "edit", "assistant": "view"}', false),
              ('sales', 'Ventas', 'Atiende solicitudes, demos y cotizaciones del sitio; ve cuentas, planes y métricas.',
                '{"site": "edit", "accounts": "view", "plans": "view", "metrics": "view", "tickets": "view"}', false)
            ON CONFLICT (code) DO NOTHING
        SQL);
        DB::statement('ALTER TABLE platform_roles ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE platform_roles FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS rls_platform_roles_platform ON platform_roles');
        DB::statement('CREATE POLICY rls_platform_roles_platform ON platform_roles TO escudo_platform USING (true) WITH CHECK (true)');
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON platform_roles TO escudo_platform');

        // El rol del equipo ya no es solo «owner» o «support»: ahora es cualquier rol de platform_roles.
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_platform_role_check');
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_platform_role_check CHECK (CASE WHEN is_platform_staff THEN platform_role IS NOT NULL ELSE platform_role IS NULL END)');
    }

    public function down(): void
    {
        DB::statement("UPDATE users SET platform_role = 'support' WHERE is_platform_staff AND platform_role NOT IN ('owner', 'support')");
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_platform_role_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_platform_role_check CHECK (CASE WHEN is_platform_staff THEN COALESCE(platform_role = ANY (ARRAY['owner', 'support']), false) ELSE platform_role IS NULL END)");
        DB::statement('DROP TABLE IF EXISTS platform_roles');
    }
};
