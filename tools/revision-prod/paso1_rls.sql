-- Paso 1 · RLS en la base real (solo lectura; lo funcional va en una transacción que se revierte).
\pset format unaligned
\pset footer off
\pset tuples_only on
select case when count(*) = 0 then 'OK   ' else 'FALLA' end || ' P1 Ninguna tabla con company_id sin RLS forzado  [' || count(*) || ']'
  from pg_class c join pg_namespace n on n.oid = c.relnamespace
 where n.nspname = 'public' and c.relkind in ('r','p') and not c.relispartition
   and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped)
   and not (c.relrowsecurity and c.relforcerowsecurity);
select case when bool_and(relrowsecurity and relforcerowsecurity) and count(*) = 2 then 'OK   ' else 'FALLA' end || ' P1 Consultas de soporte y normas legales con RLS forzado'
  from pg_class where relname in ('support_tickets', 'legal_norms') and relnamespace = 'public'::regnamespace;
begin;
set local role escudo_platform;
select case when count(*) > 0 then 'OK   ' else 'FALLA' end || ' P1 La plataforma ve las normas legales' from legal_norms;
reset role;
set local role escudo_owner;
select case when count(*) = 0 then 'OK   ' else 'FALLA' end || ' P1 El dueño de las tablas sin contexto no ve normas de empresas' from legal_norms where company_id is not null;
rollback;
select case when not exists (select 1 from information_schema.role_table_grants where table_name = 'support_tickets' and grantee = 'escudo_app')
            then 'OK   ' else 'FALLA' end || ' P1 La app de empresa no tiene permiso directo sobre consultas de soporte';
