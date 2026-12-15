<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 5 (M-WEB §9 y SCR-WEB-20):
 *  - site_pages: draft → in_review → scheduled → published → archived. «Programada» publica sola a su hora (scheduled_at);
 *    una página ya publicada puede programar sus cambios sin dejar de verse. Historial de versiones (site_page_versions):
 *    cada publicación guarda la copia publicada y se puede restaurar al borrador.
 *  - legal_document_versions: la versión con vigencia futura queda «programada» y entra en vigencia sola al llegar la fecha
 *    (recién ahí la anterior pasa a reemplazada).
 *  - demo_requests: «demo realizada» y «spam» (el spam no cuenta en los reportes).
 */
return new class extends Migration
{
    /** La copia inicial del historial se escribe con la conexión de la plataforma (RLS): la tabla ya debe existir. */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table site_pages drop constraint if exists site_pages_status_check');
        DB::statement("alter table site_pages add constraint site_pages_status_check check (status in ('draft', 'in_review', 'scheduled', 'published', 'archived'))");
        DB::statement('alter table site_pages add column if not exists scheduled_at timestamptz');
        DB::statement('alter table site_pages add column if not exists review_requested_at timestamptz');
        DB::statement('alter table site_pages add column if not exists review_requested_by uuid');
        DB::statement('alter table site_pages drop constraint if exists ck_site_pages_scheduled');
        DB::statement("alter table site_pages add constraint ck_site_pages_scheduled check (status <> 'scheduled' or scheduled_at is not null)");

        DB::statement(<<<'SQL'
            create table if not exists site_page_versions (
                id uuid primary key default uuidv7(),
                site_page_id uuid not null references site_pages(id),
                version_number integer not null,
                snapshot jsonb not null,
                published_at timestamptz not null default now(),
                published_by uuid,
                created_at timestamptz not null default now(),
                unique (site_page_id, version_number)
            )
        SQL);
        DB::statement('alter table site_page_versions enable row level security');
        DB::statement('alter table site_page_versions force row level security');
        DB::statement('drop policy if exists rls_site_page_versions_platform on site_page_versions');
        DB::statement('create policy rls_site_page_versions_platform on site_page_versions to escudo_platform using (true) with check (true)');
        DB::statement('grant select, insert on site_page_versions to escudo_platform');
        DB::statement('grant select, insert on site_page_versions to escudo_definer');

        // Cada vez que cambia la copia publicada se guarda una versión (también la publicación programada).
        DB::statement(<<<'SQL'
            create or replace function web_site_page_version() returns trigger language plpgsql as $$
            begin
              if new.published_snapshot is not null and new.published_snapshot is distinct from old.published_snapshot then
                insert into site_page_versions (site_page_id, version_number, snapshot, published_at, published_by)
                select new.id, coalesce(max(version_number), 0) + 1, new.published_snapshot, coalesce(new.published_at, now()), new.published_by
                  from site_page_versions where site_page_id = new.id;
              end if;
              return new;
            end $$
        SQL);
        DB::statement('drop trigger if exists trg_site_pages_history on site_pages');
        DB::statement('create trigger trg_site_pages_history after update of published_snapshot on site_pages for each row execute function web_site_page_version()');
        // Las páginas ya publicadas empiezan su historial con la copia actual.
        DB::connection('platform')->statement(<<<'SQL'
            insert into site_page_versions (site_page_id, version_number, snapshot, published_at, published_by)
            select id, 1, published_snapshot, published_at, published_by from site_pages p
             where published_snapshot is not null and deleted_at is null
               and not exists (select 1 from site_page_versions v where v.site_page_id = p.id)
        SQL);

        // web_publish_page (función del esquema base) publica desde draft/published/archived: el controlador pasa antes a
        // borrador la página en revisión o programada, en la misma transacción.

        DB::statement('alter table legal_document_versions drop constraint if exists legal_document_versions_status_check');
        DB::statement("alter table legal_document_versions add constraint legal_document_versions_status_check check (status in ('draft', 'approved', 'scheduled', 'published', 'superseded'))");

        DB::statement('alter table demo_requests drop constraint if exists demo_requests_status_check');
        DB::statement("alter table demo_requests add constraint demo_requests_status_check check (status in ('new', 'contacted', 'demo_scheduled', 'demo_done', 'converted', 'discarded', 'spam'))");
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists trg_site_pages_history on site_pages');
        DB::statement('drop function if exists web_site_page_version()');
        DB::statement('drop table if exists site_page_versions');
        DB::statement("update site_pages set status = 'draft' where status in ('in_review', 'scheduled')");
        DB::statement('alter table site_pages drop constraint if exists ck_site_pages_scheduled');
        DB::statement('alter table site_pages drop constraint if exists site_pages_status_check');
        DB::statement("alter table site_pages add constraint site_pages_status_check check (status in ('draft', 'published', 'archived'))");
        DB::statement('alter table site_pages drop column if exists scheduled_at, drop column if exists review_requested_at, drop column if exists review_requested_by');
        DB::statement("update legal_document_versions set status = 'approved' where status = 'scheduled'");
        DB::statement('alter table legal_document_versions drop constraint if exists legal_document_versions_status_check');
        DB::statement("alter table legal_document_versions add constraint legal_document_versions_status_check check (status in ('draft', 'approved', 'published', 'superseded'))");
        DB::statement("update demo_requests set status = 'contacted' where status = 'demo_done'");
        DB::statement("update demo_requests set status = 'discarded', discard_reason = coalesce(discard_reason, 'Spam') where status = 'spam'");
        DB::statement('alter table demo_requests drop constraint if exists demo_requests_status_check');
        DB::statement("alter table demo_requests add constraint demo_requests_status_check check (status in ('new', 'contacted', 'demo_scheduled', 'converted', 'discarded'))");
    }
};
