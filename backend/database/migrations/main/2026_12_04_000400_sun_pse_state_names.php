<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en las fichas (§9):
 *  - M-SUN inspection_dossiers «draft → collecting → ready → generated → shared → closed; generated → draft (nueva versión)».
 *    queued sin armado pedido (requested_by vacío) pasa a draft; queued con armado pedido y building pasan a collecting (el
 *    recolector toma las evidencias en segundo plano); ready_with_gaps pasa a ready (las brechas quedan como dato en gaps);
 *    archived pasa a closed. Un expediente listo que ya tuvo un enlace aprobado para el inspector pasa a shared.
 *    failed se conserva: es el fallo técnico del armado en segundo plano (error_message), que la ficha no menciona y desde el
 *    que se vuelve a armar.
 *  - M-SUN dossier_share_links «pending_approval → active → expired / revoked / exhausted»: rejected (gerencia no aprobó el
 *    enlace) pasa a revoked con su fecha; el rechazo queda en el historial de accesos (acción «rejected»).
 *  - M-PSE company_sector_packs «installed → update_available → updated; installed → uninstalled»: active pasa a installed y
 *    removed a uninstalled (eran nombres duplicados).
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, array $values, string $default, array $statements): void
    {
        DB::transaction(function () use ($table, $values, $default, $statements) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($statements as $sql) {
                DB::statement($sql);
            }
            DB::statement("alter table {$table} force row level security");
            DB::statement("alter table {$table} alter column status set default '{$default}'");
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        $this->swap('dossier_share_links', ['pending_approval', 'active', 'expired', 'revoked', 'exhausted'], 'pending_approval', [
            "update dossier_share_links set status = 'revoked', revoked_at = coalesce(revoked_at, updated_at), revoked_by = coalesce(revoked_by, updated_by) where status = 'rejected'",
        ]);
        $this->swap('inspection_dossiers', ['draft', 'collecting', 'ready', 'generated', 'shared', 'closed', 'failed'], 'draft', [
            "update inspection_dossiers set status = 'draft' where status = 'queued' and requested_by is null",
            "update inspection_dossiers set status = 'collecting' where status in ('queued', 'building')",
            "update inspection_dossiers set status = 'ready' where status = 'ready_with_gaps'",
            "update inspection_dossiers set status = 'closed' where status = 'archived'",
            "update inspection_dossiers d set status = 'shared' where status = 'ready' and exists (select 1 from dossier_share_links l
               where l.dossier_id = d.id and l.deleted_at is null and l.approved_at is not null)",
        ]);
        $this->swap('company_sector_packs', ['installed', 'update_available', 'updated', 'uninstalled'], 'installed', [
            "update company_sector_packs set status = 'installed' where status = 'active'",
            "update company_sector_packs set status = 'uninstalled', uninstalled_at = coalesce(uninstalled_at, updated_at) where status = 'removed'",
        ]);
    }

    public function down(): void
    {
        $this->swap('dossier_share_links', ['pending_approval', 'active', 'expired', 'exhausted', 'revoked', 'rejected'], 'active', [
            "update dossier_share_links l set status = 'rejected' where status = 'revoked' and approved_at is null
               and exists (select 1 from dossier_share_accesses a where a.share_link_id = l.id and a.action = 'rejected')",
        ]);
        $this->swap('inspection_dossiers', ['queued', 'building', 'ready', 'ready_with_gaps', 'failed', 'archived'], 'queued', [
            "update inspection_dossiers set status = 'queued' where status in ('draft', 'collecting')",
            "update inspection_dossiers set status = case when coalesce(jsonb_array_length(case when jsonb_typeof(gaps) = 'array' then gaps end), 0) > 0
               then 'ready_with_gaps' else 'ready' end where status in ('ready', 'generated', 'shared')",
            "update inspection_dossiers set status = 'archived' where status = 'closed'",
        ]);
        $this->swap('company_sector_packs', ['installed', 'update_available', 'updated', 'uninstalled', 'active', 'removed'], 'active', []);
    }
};
