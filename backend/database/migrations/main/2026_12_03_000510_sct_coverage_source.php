<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-SCT §5: origen de la cobertura (source): constancia o planilla importada. La conciliación (SCR-SCT-02) registra las
 * coberturas como «planilla importada» y guarda el archivo de asegurados que se subió en file_id.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("ALTER TABLE sctr_coverages ADD COLUMN IF NOT EXISTS source text NOT NULL DEFAULT 'certificate'");
        DB::statement('ALTER TABLE sctr_coverages DROP CONSTRAINT IF EXISTS ck_sctr_coverages_source');
        DB::statement("ALTER TABLE sctr_coverages ADD CONSTRAINT ck_sctr_coverages_source CHECK (source IN ('certificate', 'imported_payroll'))");
        DB::statement("COMMENT ON COLUMN sctr_coverages.source IS '[SCT] Origen de la cobertura: constancia o planilla importada (M-SCT §5)'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sctr_coverages DROP COLUMN IF EXISTS source');
    }
};
