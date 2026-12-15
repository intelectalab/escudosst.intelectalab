<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 5 · M-WEB §9 y SCR-WEB-23 (site_testimonials):
 *  draft → pending_approval → approved → published → withdrawn; pending_approval → rejected.
 *  «Por aprobar» exige el consentimiento adjunto (archivo, o el que da el administrador de cuenta en la aplicación) salvo los
 *  de ejemplo; con el logo de la empresa se pide además el consentimiento de la empresa (RN-WEB-12). En el sitio sale solo
 *  lo «publicado». Los existentes pasan: pendiente → por aprobar, aprobado → publicado, oculto → retirado.
 */
return new class extends Migration
{
    /** Los datos se pasan con la conexión de la plataforma (RLS): los cambios de estructura ya deben estar hechos. */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table site_testimonials add column if not exists consent_file_id uuid');
        DB::statement('alter table site_testimonials add column if not exists consent_given_at timestamptz');
        DB::statement('alter table site_testimonials add column if not exists company_logo_file_id uuid');
        DB::statement('alter table site_testimonials add column if not exists company_consent_file_id uuid');
        DB::statement('alter table site_testimonials add column if not exists rejected_reason text');
        DB::statement('alter table site_testimonials add column if not exists published_at timestamptz');
        DB::statement('alter table site_testimonials drop constraint if exists site_testimonials_status_check');
        DB::statement('alter table site_testimonials drop constraint if exists ck_site_testimonials_rejected');
        foreach (DB::select("select conname from pg_constraint where conrelid = 'site_testimonials'::regclass and contype = 'c' and pg_get_constraintdef(oid) like '%approved_at%'") as $c) {
            DB::statement("alter table site_testimonials drop constraint {$c->conname}");
        }

        $p = DB::connection('platform');
        // Los enviados desde la aplicación ya traen el consentimiento dado ahí (constancia en consent_evidence).
        $p->update("update site_testimonials set consent_given_at = coalesce(consent_given_at, created_at) where publication_consent and consent_evidence like 'Dado en la aplicación%'");
        $p->update("update site_testimonials set status = case status when 'pending' then 'pending_approval' when 'approved' then 'published' when 'hidden' then 'withdrawn' else status end,
                           published_at = case when status = 'approved' then coalesce(approved_at, updated_at) else published_at end
                     where status in ('pending', 'approved', 'hidden')");

        DB::statement("alter table site_testimonials add constraint site_testimonials_status_check
                       check (status in ('draft', 'pending_approval', 'approved', 'published', 'withdrawn', 'rejected'))");
        DB::statement("alter table site_testimonials add constraint ck_site_testimonials_approved
                       check (status not in ('approved', 'published') or ((publication_consent or is_example) and approved_at is not null))");
        DB::statement("alter table site_testimonials add constraint ck_site_testimonials_rejected check (status <> 'rejected' or rejected_reason is not null)");
    }

    public function down(): void
    {
        DB::statement('alter table site_testimonials drop constraint if exists site_testimonials_status_check');
        DB::statement('alter table site_testimonials drop constraint if exists ck_site_testimonials_approved');
        DB::statement('alter table site_testimonials drop constraint if exists ck_site_testimonials_rejected');
        DB::connection('platform')->update("update site_testimonials set status = case when status in ('approved', 'published') then 'approved'
                                              when status in ('draft', 'pending_approval') then 'pending' else 'hidden' end");
        DB::statement("alter table site_testimonials add constraint site_testimonials_status_check check (status in ('pending', 'approved', 'hidden'))");
        DB::statement('alter table site_testimonials drop column if exists consent_file_id, drop column if exists consent_given_at, drop column if exists company_logo_file_id,
                       drop column if exists company_consent_file_id, drop column if exists rejected_reason, drop column if exists published_at');
    }
};
