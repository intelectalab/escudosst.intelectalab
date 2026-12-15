<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fin de la conservación de una empresa cancelada (decisión del 15/12/2026: anonimizar y conservar): fecha del aviso al
 * administrador (30 días antes) y fecha en que se anonimizó. data_retention_until ya existía.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table companies add column if not exists retention_notice_at timestamptz');
        DB::statement('alter table companies add column if not exists anonymized_at timestamptz');
        DB::statement("comment on column companies.anonymized_at is 'Al vencer data_retention_until: datos personales borrados; registros legales conservados'");
    }

    public function down(): void
    {
        DB::statement('alter table companies drop column if exists anonymized_at');
        DB::statement('alter table companies drop column if exists retention_notice_at');
    }
};
