-- Usuarios, contraseñas y dueños de la base médica (ver roles-main.sql). Son propios de esta base: aunque alguno se llame igual que
-- en la principal, vive en otro servidor de PostgreSQL y tiene otra contraseña, igual que la clave maestra.
SET log_statement = 'none';
SET log_min_error_statement = 'panic';
SET log_min_duration_statement = -1;
SET client_min_messages = 'warning';

DO $$
DECLARE r text;
BEGIN
  FOREACH r IN ARRAY ARRAY['escudo_med_api', 'escudo_med_owner_login', 'escudo_backup', 'escudo_restore'] LOOP
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN EXECUTE format('CREATE ROLE %I LOGIN', r); END IF;
  END LOOP;
END $$;
GRANT escudo_med_app TO escudo_med_api;
GRANT escudo_med_owner TO escudo_med_owner_login;
GRANT pg_read_all_data TO escudo_backup;
GRANT CREATE, USAGE ON SCHEMA public TO escudo_med_owner;

ALTER ROLE escudo_med_api         LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'api';
ALTER ROLE escudo_med_owner_login LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'owner';
ALTER ROLE escudo_backup          LOGIN NOSUPERUSER BYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'backup';
ALTER ROLE escudo_restore         LOGIN NOSUPERUSER BYPASSRLS CREATEDB NOCREATEROLE PASSWORD :'restore';
ALTER ROLE postgres               PASSWORD :'super';
ALTER ROLE escudo_med_owner_login IN DATABASE escudo_medical SET role TO 'escudo_med_owner';

DO $$
DECLARE r record;
BEGIN
  FOR r IN SELECT c.oid::regclass AS t, c.relkind FROM pg_class c
            WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v') AND pg_get_userbyid(c.relowner) IN ('postgres', 'escudo_med_owner_login') LOOP
    EXECUTE format('ALTER %s %s OWNER TO escudo_med_owner', CASE r.relkind WHEN 'v' THEN 'VIEW' ELSE 'TABLE' END, r.t);
  END LOOP;
  FOR r IN SELECT p.oid::regprocedure AS f FROM pg_proc p
            WHERE p.pronamespace = 'public'::regnamespace AND NOT p.prosecdef AND pg_get_userbyid(p.proowner) IN ('postgres', 'escudo_med_owner_login') LOOP
    EXECUTE format('ALTER ROUTINE %s OWNER TO escudo_med_owner', r.f);
  END LOOP;
END $$;
