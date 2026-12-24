<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Inicio del auditor externo: qué registros ya abrió, los documentos que pide a la empresa y sus notas privadas.
 * Las notas las protege la base: ni la empresa ni otra persona las lee (la política exige ser su autor).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create table if not exists audit_record_views (
              company_id uuid not null references companies (id),
              user_id uuid not null references users (id),
              table_name text not null,
              record_id uuid not null,
              viewed_at timestamptz not null default now(),
              primary key (company_id, user_id, table_name, record_id)
            );
            create table if not exists audit_document_requests (
              id uuid primary key default uuidv7(),
              company_id uuid not null references companies (id),
              requested_by uuid not null references users (id),
              body text not null check (length(btrim(body)) between 3 and 300),
              status text not null default 'pending' check (status in ('pending', 'answered')),
              reply text,
              file_id uuid,
              answered_by uuid references users (id),
              answered_at timestamptz,
              created_at timestamptz not null default now(),
              deleted_at timestamptz,
              constraint fk_audit_document_requests_file foreign key (company_id, file_id) references files (company_id, id),
              constraint ck_audit_document_requests_answer check (status = 'pending' or (answered_by is not null and answered_at is not null and (file_id is not null or reply is not null)))
            );
            create index if not exists idx_audit_document_requests_company on audit_document_requests (company_id, status, created_at) where deleted_at is null;
            create table if not exists auditor_notes (
              id uuid primary key default uuidv7(),
              company_id uuid not null references companies (id),
              user_id uuid not null references users (id),
              body text not null check (length(btrim(body)) between 1 and 4000),
              created_at timestamptz not null default now(),
              updated_at timestamptz not null default now(),
              deleted_at timestamptz
            );
            create index if not exists idx_auditor_notes_owner on auditor_notes (company_id, user_id, created_at) where deleted_at is null;

            alter table audit_record_views owner to escudo_owner;
            alter table audit_document_requests owner to escudo_owner;
            alter table auditor_notes owner to escudo_owner;
            alter table audit_record_views enable row level security;
            alter table audit_record_views force row level security;
            alter table audit_document_requests enable row level security;
            alter table audit_document_requests force row level security;
            alter table auditor_notes enable row level security;
            alter table auditor_notes force row level security;
            drop policy if exists rls_audit_record_views_owner on audit_record_views;
            create policy rls_audit_record_views_owner on audit_record_views to escudo_app
              using (company_id = nullif(current_setting('app.company_id', true), '')::uuid and user_id = app_user_id())
              with check (company_id = nullif(current_setting('app.company_id', true), '')::uuid and user_id = app_user_id());
            drop policy if exists rls_audit_document_requests_company on audit_document_requests;
            create policy rls_audit_document_requests_company on audit_document_requests to escudo_app
              using (company_id = nullif(current_setting('app.company_id', true), '')::uuid)
              with check (company_id = nullif(current_setting('app.company_id', true), '')::uuid);
            drop policy if exists rls_auditor_notes_owner on auditor_notes;
            create policy rls_auditor_notes_owner on auditor_notes to escudo_app
              using (company_id = nullif(current_setting('app.company_id', true), '')::uuid and user_id = app_user_id())
              with check (company_id = nullif(current_setting('app.company_id', true), '')::uuid and user_id = app_user_id());
            grant select, insert on audit_record_views to escudo_app;
            grant select, insert, update on audit_document_requests to escudo_app;
            grant select, insert, update on auditor_notes to escudo_app;
            comment on table audit_record_views is '[AUI] Registros que el auditor externo ya abrió (su avance; solo lo ve él)';
            comment on table audit_document_requests is '[AUI] Documentos que el auditor externo pide a la empresa y su respuesta';
            comment on table auditor_notes is '[AUI] Notas privadas del auditor externo: solo las lee su autor';
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists auditor_notes');
        DB::statement('drop table if exists audit_document_requests');
        DB::statement('drop table if exists audit_record_views');
    }
};
