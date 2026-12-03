<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M-ING RN-ING-05: los eventos de garita (y sus visitas) se conservan access_retention_days. Son inalterables, así que solo
 * la tarea de conservación (rol dueño, con app.retention_purge = 'access' y la empresa fijada) puede borrarlos.
 * Sin esto, fijar access_retention_days > 0 hacía fallar la revisión nocturna de la empresa.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        foreach (['access_events', 'access_visits'] as $t) {
            DB::statement("drop trigger if exists trg_{$t}_immutable on {$t}");
            DB::statement("create trigger trg_{$t}_immutable before update on {$t} for each statement execute function trg_forbid_mutation()");
            DB::statement("drop trigger if exists trg_{$t}_no_delete on {$t}");
            DB::statement("create trigger trg_{$t}_no_delete before delete on {$t} for each statement
                            when (current_setting('app.retention_purge', true) is distinct from 'access') execute function trg_forbid_mutation()");
            DB::statement("drop policy if exists rls_{$t}_owner_purge_read on {$t}");
            DB::statement("create policy rls_{$t}_owner_purge_read on {$t} for select to escudo_owner
                            using (company_id = nullif(current_setting('app.company_id', true), '')::uuid)");
            DB::statement("drop policy if exists rls_{$t}_owner_purge on {$t}");
            DB::statement("create policy rls_{$t}_owner_purge on {$t} for delete to escudo_owner
                            using (company_id = nullif(current_setting('app.company_id', true), '')::uuid and current_setting('app.retention_purge', true) = 'access')");
        }
    }

    public function down(): void
    {
        foreach (['access_events', 'access_visits'] as $t) {
            DB::statement("drop policy if exists rls_{$t}_owner_purge on {$t}");
            DB::statement("drop policy if exists rls_{$t}_owner_purge_read on {$t}");
            DB::statement("drop trigger if exists trg_{$t}_no_delete on {$t}");
            DB::statement("drop trigger if exists trg_{$t}_immutable on {$t}");
            DB::statement("create trigger trg_{$t}_immutable before update or delete on {$t} for each statement execute function trg_forbid_mutation()");
        }
    }
};
