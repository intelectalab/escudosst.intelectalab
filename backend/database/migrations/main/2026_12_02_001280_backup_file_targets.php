<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Copias de seguridad (docs/15 §9): además de las dos bases, se respaldan los archivos subidos y los archivos médicos
 * (cifrados aparte). backup_runs acepta esos dos destinos.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table backup_runs drop constraint if exists backup_runs_target_check');
        DB::statement("alter table backup_runs add constraint backup_runs_target_check check (target = any (array['main'::text, 'medical'::text, 'files'::text, 'medical_files'::text]))");
    }

    public function down(): void
    {
        DB::statement("delete from backup_runs where target in ('files', 'medical_files')");
        DB::statement('alter table backup_runs drop constraint if exists backup_runs_target_check');
        DB::statement("alter table backup_runs add constraint backup_runs_target_check check (target = any (array['main'::text, 'medical'::text]))");
    }
};
