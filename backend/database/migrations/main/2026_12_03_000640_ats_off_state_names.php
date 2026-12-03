<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en las fichas (§9):
 *  - M-ATS: ats_forms «draft → signed_by_team → active → closed; active → not_closed». El equipo firma (signed pasa a
 *    signed_by_team) y el supervisor valida: el ATS queda «activo» (in_execution pasa a active). Se conserva cancelled (anular).
 *  - M-OFF: sync_batches «received → processing → completed / completed_with_conflicts / failed»
 *    (applied → completed, partially_applied → completed_with_conflicts, rejected → failed).
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, array $values, array $renames): void
    {
        DB::transaction(function () use ($table, $values, $renames) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($renames as $from => $to) {
                DB::statement("update {$table} set status = ? where status = ?", [$to, $from]);
            }
            DB::statement("alter table {$table} force row level security");
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        $this->swap('ats_forms', ['draft', 'signed_by_team', 'active', 'closed', 'cancelled', 'not_closed'], ['signed' => 'signed_by_team', 'in_execution' => 'active']);
        $this->swap('sync_batches', ['received', 'processing', 'completed', 'completed_with_conflicts', 'failed'],
            ['applied' => 'completed', 'partially_applied' => 'completed_with_conflicts', 'rejected' => 'failed']);
        // M-OFF §9: sync_conflicts «open → resolved»; va a la par de la resolución elegida (pending = abierto).
        DB::statement("alter table sync_conflicts add column if not exists status text not null default 'open'");
        DB::statement("alter table sync_conflicts drop constraint if exists sync_conflicts_status_check");
        DB::statement("alter table sync_conflicts add constraint sync_conflicts_status_check check (status in ('open', 'resolved'))");
        DB::transaction(function () {
            DB::statement('alter table sync_conflicts no force row level security');
            DB::statement("update sync_conflicts set status = 'resolved' where resolution <> 'pending' and status = 'open'");
            DB::statement('alter table sync_conflicts force row level security');
        });
        DB::statement('alter table sync_conflicts drop constraint if exists ck_sync_conflicts_2');
        DB::statement("alter table sync_conflicts add constraint ck_sync_conflicts_2 check ((status = 'open') = (resolution = 'pending'))");
        DB::statement("comment on column sync_conflicts.status is 'open → resolved (M-OFF §9)'");
    }

    public function down(): void
    {
        DB::statement('alter table sync_conflicts drop constraint if exists ck_sync_conflicts_2');
        DB::statement('alter table sync_conflicts drop column if exists status');
        $this->swap('ats_forms', ['draft', 'signed', 'in_execution', 'closed', 'cancelled', 'not_closed'], ['signed_by_team' => 'signed', 'active' => 'in_execution']);
        $this->swap('sync_batches', ['received', 'processing', 'applied', 'partially_applied', 'rejected'],
            ['completed' => 'applied', 'completed_with_conflicts' => 'partially_applied', 'failed' => 'rejected']);
    }
};
