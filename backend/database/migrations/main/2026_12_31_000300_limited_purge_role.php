<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * docs/10 §9: las limpiezas automáticas dejan de usar al dueño de las tablas. El rol «escudo_purge» (lo usa solo el programador) no
 * lee ni borra ninguna tabla: solo puede llamar a estas cuatro funciones, que borran lo que ya venció y nada más.
 * Además, todo lo creado por migraciones queda a nombre de «escudo_owner», también de aquí en adelante: con un solo dueño, una copia
 * restaurada y las particiones que crea la limpieza no quedan repartidas entre dos.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
DO $$
BEGIN
  -- Lo crean docker/postgres/init-main.sh y deploy/escudo.sh (el dueño de las tablas no puede crear usuarios).
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'escudo_purge') THEN
    RAISE EXCEPTION 'Falta el rol escudo_purge. En el servidor lo crea ./deploy/escudo.sh update; en local: CREATE ROLE escudo_purge NOLOGIN;';
  END IF;
  IF current_user = 'escudo_owner_login' THEN
    REASSIGN OWNED BY escudo_owner_login TO escudo_owner;
    -- Solo en esta base: en otra del mismo servidor aún puede haber tablas a nombre de escudo_owner_login.
    EXECUTE format('ALTER ROLE escudo_owner_login IN DATABASE %I SET role TO ''escudo_owner''', current_database());
  END IF;
END $$;

CREATE OR REPLACE FUNCTION public.purge_web_partitions(p_table text, p_months integer) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  v_min timestamptz;
  v_month date;
  v_last date := (date_trunc('month', now() AT TIME ZONE 'America/Lima') + interval '2 months')::date;
  v_made integer := 0;
  v_dropped text[] := '{}';
BEGIN
  IF p_table NOT IN ('site_events', 'chatbot_messages') THEN
    RAISE EXCEPTION 'tabla inválida' USING ERRCODE = 'invalid_parameter_value';
  END IF;
  -- El dueño solo ve las filas de todas las empresas sin FORCE: se quita un momento en la partición por defecto y se vuelve a poner.
  EXECUTE format('ALTER TABLE %I NO FORCE ROW LEVEL SECURITY', p_table || '_default');
  EXECUTE format('SELECT min(occurred_at) FROM %I', p_table || '_default') INTO v_min;
  EXECUTE format('ALTER TABLE %I FORCE ROW LEVEL SECURITY', p_table || '_default');
  v_month := date_trunc('month', coalesce(v_min, now()) AT TIME ZONE 'America/Lima')::date;
  WHILE v_month <= v_last LOOP
    PERFORM web_partition_month(p_table, v_month);
    v_made := v_made + 1;
    v_month := (v_month + interval '1 month')::date;
  END LOOP;
  IF p_months >= 1 THEN
    v_dropped := web_drop_expired_partitions(p_table, p_months);
  END IF;
  RETURN jsonb_build_object('partitions', v_made, 'dropped', to_jsonb(v_dropped));
END $$;

CREATE OR REPLACE FUNCTION public.purge_cookie_consents(p_months integer) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_n integer;
BEGIN
  IF p_months IS NULL OR p_months < 1 THEN
    RAISE EXCEPTION 'conservación inválida' USING ERRCODE = 'invalid_parameter_value';
  END IF;
  PERFORM set_config('app.retention_purge', 'cookie_consents', true);
  DELETE FROM cookie_consents WHERE consented_at < now() - make_interval(months => p_months);
  GET DIAGNOSTICS v_n = ROW_COUNT;
  PERFORM set_config('app.retention_purge', '', true);
  RETURN v_n;
END $$;

CREATE OR REPLACE FUNCTION public.purge_xapi_statements(p_company uuid, p_ids uuid[]) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_n integer;
BEGIN
  IF p_company IS NULL THEN
    RAISE EXCEPTION 'falta la empresa' USING ERRCODE = 'invalid_parameter_value';
  END IF;
  PERFORM set_config('app.company_id', p_company::text, true), set_config('app.retention_purge', 'xapi_statements', true);
  DELETE FROM xapi_statements WHERE company_id = p_company AND id = ANY (p_ids);
  GET DIAGNOSTICS v_n = ROW_COUNT;
  PERFORM set_config('app.company_id', '', true), set_config('app.retention_purge', '', true);
  RETURN v_n;
END $$;

CREATE OR REPLACE FUNCTION public.purge_access_events(p_company uuid, p_days integer) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_n integer;
BEGIN
  IF p_company IS NULL OR p_days IS NULL OR p_days < 1 THEN
    RAISE EXCEPTION 'empresa o conservación inválida' USING ERRCODE = 'invalid_parameter_value';
  END IF;
  PERFORM set_config('app.company_id', p_company::text, true), set_config('app.retention_purge', 'access', true);
  DELETE FROM access_visits v USING access_events e
   WHERE v.company_id = p_company AND e.company_id = v.company_id AND e.id = v.access_event_id AND e.occurred_at < now() - make_interval(days => p_days);
  DELETE FROM access_events WHERE company_id = p_company AND occurred_at < now() - make_interval(days => p_days);
  GET DIAGNOSTICS v_n = ROW_COUNT;
  PERFORM set_config('app.company_id', '', true), set_config('app.retention_purge', '', true);
  RETURN v_n;
END $$;

ALTER FUNCTION public.purge_web_partitions(text, integer) OWNER TO escudo_owner;
ALTER FUNCTION public.purge_cookie_consents(integer) OWNER TO escudo_owner;
ALTER FUNCTION public.purge_xapi_statements(uuid, uuid[]) OWNER TO escudo_owner;
ALTER FUNCTION public.purge_access_events(uuid, integer) OWNER TO escudo_owner;
REVOKE ALL ON FUNCTION public.purge_web_partitions(text, integer), public.purge_cookie_consents(integer),
  public.purge_xapi_statements(uuid, uuid[]), public.purge_access_events(uuid, integer) FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO escudo_purge;
GRANT EXECUTE ON FUNCTION public.purge_web_partitions(text, integer), public.purge_cookie_consents(integer),
  public.purge_xapi_statements(uuid, uuid[]), public.purge_access_events(uuid, integer) TO escudo_purge;
-- La prueba rápida compara las migraciones aplicadas sin necesitar al dueño.
GRANT SELECT ON migrations TO escudo_platform;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS public.purge_web_partitions(text, integer), public.purge_cookie_consents(integer),
            public.purge_xapi_statements(uuid, uuid[]), public.purge_access_events(uuid, integer)');
    }
};
