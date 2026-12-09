<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lo encontró database/tests/pruebas_aislamiento.sql («toda tabla con company_id tiene RLS habilitado y forzado"):
 *  - support_tickets no tenía RLS. Solo la usa el equipo de la plataforma (escudo_platform): política para ese rol.
 *  - legal_norms tenía RLS sin forzar (su dueño lo saltaba). Se fuerza, igual que legal_parameters.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public const SQL = <<<'SQL'
ALTER TABLE support_tickets ENABLE ROW LEVEL SECURITY;
ALTER TABLE support_tickets FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS rls_support_tickets_platform ON support_tickets;
CREATE POLICY rls_support_tickets_platform ON support_tickets TO escudo_platform USING (true) WITH CHECK (true);
ALTER TABLE legal_norms FORCE ROW LEVEL SECURITY;
SQL;

    public function up(): void
    {
        DB::unprepared(self::SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE legal_norms NO FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS rls_support_tickets_platform ON support_tickets;
            ALTER TABLE support_tickets NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE support_tickets DISABLE ROW LEVEL SECURITY;
        SQL);
    }
};
