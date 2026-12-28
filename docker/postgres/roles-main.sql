-- Usuarios, contraseñas y dueños de la base principal. Lo corre «deploy/escudo.sh» dentro del contenedor pg-main (nunca desde un
-- programa de la aplicación) en cada actualización; se puede repetir. Las contraseñas llegan como variables de psql: \set.
-- Nada de esto queda en el registro de PostgreSQL ni en pg_stat_statements.
SET log_statement = 'none';
SET log_min_error_statement = 'panic';
SET log_min_duration_statement = -1;
SET pg_stat_statements.track = 'none';
SET client_min_messages = 'warning';

-- Roles sin inicio de sesión que las migraciones necesitan y el dueño de las tablas no puede crear.
DO $$
DECLARE r text;
BEGIN
  FOREACH r IN ARRAY ARRAY['escudo_readonly', 'escudo_purge'] LOOP
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN EXECUTE format('CREATE ROLE %I NOLOGIN NOBYPASSRLS', r); END IF;
  END LOOP;
  FOREACH r IN ARRAY ARRAY['escudo_api', 'escudo_platform_login', 'escudo_owner_login', 'escudo_purge_login', 'escudo_backup', 'escudo_restore'] LOOP
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN EXECUTE format('CREATE ROLE %I LOGIN', r); END IF;
  END LOOP;
END $$;
GRANT escudo_app TO escudo_api;
GRANT escudo_platform TO escudo_platform_login;
GRANT escudo_owner TO escudo_owner_login;
GRANT escudo_purge TO escudo_purge_login;
GRANT pg_read_all_data TO escudo_backup;

ALTER ROLE escudo_api            LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'api';
ALTER ROLE escudo_platform_login LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'platform';
ALTER ROLE escudo_owner_login    LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'owner';
ALTER ROLE escudo_purge_login    LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'purge';
-- Copias: lee todas las filas y nada más. Prueba de restauración: solo crea y borra sus bases temporales.
ALTER ROLE escudo_backup         LOGIN NOSUPERUSER BYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'backup';
ALTER ROLE escudo_restore        LOGIN NOSUPERUSER BYPASSRLS CREATEDB NOCREATEROLE PASSWORD :'restore';
ALTER ROLE postgres              PASSWORD :'super';
-- Lo que creen las migraciones queda a nombre de escudo_owner, no del usuario con el que entran.
ALTER ROLE escudo_owner_login IN DATABASE escudo_main SET role TO 'escudo_owner';

-- Un solo dueño, que no es superusuario. Las funciones SECURITY DEFINER siguen siendo de su rol acotado (escudo_definer).
DO $$
DECLARE r record;
BEGIN
  FOR r IN SELECT c.oid::regclass AS t, c.relkind FROM pg_class c
            WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
              AND pg_get_userbyid(c.relowner) IN ('postgres', 'escudo_owner_login')
              AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('e', 'a', 'i') AND (d.deptype = 'e' OR c.relkind = 'S')) LOOP
    EXECUTE format('ALTER %s %s OWNER TO escudo_owner', CASE r.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END, r.t);
  END LOOP;
  FOR r IN SELECT p.oid::regprocedure AS f FROM pg_proc p
            WHERE p.pronamespace = 'public'::regnamespace AND NOT p.prosecdef AND pg_get_userbyid(p.proowner) IN ('postgres', 'escudo_owner_login')
              AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e') LOOP
    EXECUTE format('ALTER ROUTINE %s OWNER TO escudo_owner', r.f);
  END LOOP;
END $$;

-- Extensiones: solo las puede crear la clave maestra, así que se dejan listas antes de las migraciones.
DO $$ BEGIN
  IF current_setting('shared_preload_libraries') LIKE '%pg_stat_statements%' THEN CREATE EXTENSION IF NOT EXISTS pg_stat_statements; END IF;
END $$;
