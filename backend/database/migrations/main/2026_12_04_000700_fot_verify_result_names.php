<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-FOT §9: el fotocheck habilitado se guarda «enabled» o «expiring» (2026_12_04_000100). La función pública
 * public_verify_credential (SECURITY DEFINER, del rol escudo_definer) aún traduce el nombre anterior 'active' y el rol
 * dueño no puede reemplazarla. La respuesta la corrige PrintController::verifyCredential; este disparador deja también
 * correcta la bitácora de verificaciones (resultado y copia de la respuesta) antes de guardarla.
 * En bases nuevas la función ya viene corregida en database/schema_main.sql y el disparador no cambia nada.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.trg_credential_verifications_result() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
  v_status text;
  v_expires date;
BEGIN
  IF NEW.result = 'not_enabled' THEN
    SELECT status, expires_on INTO v_status, v_expires FROM credentials WHERE id = NEW.credential_id;
    IF v_status IN ('enabled', 'expiring') THEN
      NEW.result := CASE WHEN v_expires IS NOT NULL AND v_expires < (now() AT TIME ZONE 'America/Lima')::date THEN 'expired' ELSE 'enabled' END;
      IF NEW.response_snapshot IS NOT NULL THEN
        NEW.response_snapshot := jsonb_set(NEW.response_snapshot, '{result}', to_jsonb(NEW.result)) || jsonb_build_object('blocking_reasons', '[]'::jsonb);
      END IF;
    END IF;
  END IF;
  RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS trg_credential_verifications_result ON public.credential_verifications;
CREATE TRIGGER trg_credential_verifications_result BEFORE INSERT ON public.credential_verifications
  FOR EACH ROW EXECUTE FUNCTION public.trg_credential_verifications_result();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_credential_verifications_result ON public.credential_verifications; DROP FUNCTION IF EXISTS public.trg_credential_verifications_result();');
    }
};
