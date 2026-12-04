<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Endurecimiento de aislamiento en la base principal:
 *  - RLS forzado en signature_strokes (por empresa), audit_archives (por empresa + plataforma) y user_signatures (escritura solo del propio usuario; lectura propia o dentro de la misma empresa para impresión de certificados).
 *  - platform_providers deja de ser legible por escudo_app (Providers::get usa la conexión platform).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE signature_strokes ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE signature_strokes FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS rls_signature_strokes_company ON signature_strokes');
        DB::statement('DROP POLICY IF EXISTS rls_signature_strokes_company_insert ON signature_strokes');
        DB::statement("CREATE POLICY rls_signature_strokes_company ON signature_strokes FOR SELECT TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid)");
        DB::statement("CREATE POLICY rls_signature_strokes_company_insert ON signature_strokes FOR INSERT TO escudo_app WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid)");

        DB::statement('ALTER TABLE user_signatures ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE user_signatures FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_read ON user_signatures');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_insert ON user_signatures');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_update ON user_signatures');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_delete ON user_signatures');
        DB::statement(<<<'SQL'
            CREATE POLICY rls_user_signatures_read ON user_signatures FOR SELECT TO escudo_app USING (
                user_id = NULLIF(current_setting('app.user_id', true), '')::uuid
                OR EXISTS (
                    SELECT 1 FROM memberships m
                    WHERE m.user_id = user_signatures.user_id
                      AND m.company_id = NULLIF(current_setting('app.company_id', true), '')::uuid
                )
            )
        SQL);
        DB::statement("CREATE POLICY rls_user_signatures_insert ON user_signatures FOR INSERT TO escudo_app WITH CHECK (user_id = NULLIF(current_setting('app.user_id', true), '')::uuid)");
        DB::statement("CREATE POLICY rls_user_signatures_update ON user_signatures FOR UPDATE TO escudo_app USING (user_id = NULLIF(current_setting('app.user_id', true), '')::uuid) WITH CHECK (user_id = NULLIF(current_setting('app.user_id', true), '')::uuid)");
        DB::statement("CREATE POLICY rls_user_signatures_delete ON user_signatures FOR DELETE TO escudo_app USING (user_id = NULLIF(current_setting('app.user_id', true), '')::uuid)");

        DB::statement('ALTER TABLE audit_archives ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE audit_archives FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS rls_audit_archives_company ON audit_archives');
        DB::statement('DROP POLICY IF EXISTS rls_audit_archives_platform ON audit_archives');
        DB::statement("CREATE POLICY rls_audit_archives_company ON audit_archives TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid)");
        DB::statement('CREATE POLICY rls_audit_archives_platform ON audit_archives TO escudo_platform USING (true) WITH CHECK (true)');

        DB::statement('REVOKE ALL ON TABLE platform_providers FROM escudo_app');
    }

    public function down(): void
    {
        DB::statement('GRANT SELECT ON TABLE platform_providers TO escudo_app');

        DB::statement('DROP POLICY IF EXISTS rls_audit_archives_platform ON audit_archives');
        DB::statement('DROP POLICY IF EXISTS rls_audit_archives_company ON audit_archives');
        DB::statement('ALTER TABLE audit_archives NO FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE audit_archives DISABLE ROW LEVEL SECURITY');

        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_delete ON user_signatures');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_update ON user_signatures');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_insert ON user_signatures');
        DB::statement('DROP POLICY IF EXISTS rls_user_signatures_read ON user_signatures');
        DB::statement('ALTER TABLE user_signatures NO FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE user_signatures DISABLE ROW LEVEL SECURITY');

        DB::statement('DROP POLICY IF EXISTS rls_signature_strokes_company_insert ON signature_strokes');
        DB::statement('DROP POLICY IF EXISTS rls_signature_strokes_company ON signature_strokes');
        DB::statement('ALTER TABLE signature_strokes NO FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE signature_strokes DISABLE ROW LEVEL SECURITY');
    }
};
