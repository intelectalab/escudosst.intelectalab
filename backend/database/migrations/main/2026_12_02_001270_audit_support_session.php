<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M-AUD RN-AUD-03: toda acción hecha en una sesión de soporte lleva is_support_session = true y el identificador de la
 * autorización. La petición fija app.support_grant_id (SetTenantContext) y este disparador lo aplica antes de la cadena
 * de la bitácora (los disparadores BEFORE corren en orden de nombre: trg_audit_logs_a_support antes que _chain).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- RN-AUD-03: lo hecho en una sesión de soporte autorizada queda marcado, con el identificador de la autorización
-- (app.support_grant_id lo fija la petición). Corre antes de la cadena (los disparadores van en orden de nombre).
CREATE OR REPLACE FUNCTION public.trg_audit_logs_support() RETURNS trigger
LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
  IF NEW.company_id IS NOT NULL AND nullif(current_setting('app.support_grant_id', true), '') IS NOT NULL THEN
    NEW.is_support_session := true;
    IF NEW.changes IS NULL OR jsonb_typeof(NEW.changes) = 'object' THEN
      NEW.changes := coalesce(NEW.changes, '{}'::jsonb) || jsonb_build_object('support_access_grant_id', current_setting('app.support_grant_id', true));
    END IF;
  END IF;
  RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS trg_audit_logs_a_support ON audit_logs;
CREATE TRIGGER trg_audit_logs_a_support BEFORE INSERT ON audit_logs FOR EACH ROW EXECUTE FUNCTION trg_audit_logs_support();
SQL);
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists trg_audit_logs_a_support on audit_logs');
        DB::statement('drop function if exists public.trg_audit_logs_support()');
    }
};
