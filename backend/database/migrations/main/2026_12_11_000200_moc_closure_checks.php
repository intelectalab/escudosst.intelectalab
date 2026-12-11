<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MOC-03: al cerrar un cambio se verifica que se actualizaron el IPERC (ya se exige), los PETS y las capacitaciones.
 * Cada uno se marca «Actualizado» o «No aplica»; sin esa marca el cambio no se cierra.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE change_requests ADD COLUMN IF NOT EXISTS pets_review text CHECK (pets_review IN ('updated', 'not_applicable'))");
        DB::statement("ALTER TABLE change_requests ADD COLUMN IF NOT EXISTS training_review text CHECK (training_review IN ('updated', 'not_applicable'))");
        DB::statement("COMMENT ON COLUMN change_requests.pets_review IS 'MOC-03: PETS actualizados al cerrar el cambio (updated / not_applicable)'");
        DB::statement("COMMENT ON COLUMN change_requests.training_review IS 'MOC-03: capacitaciones actualizadas al cerrar el cambio (updated / not_applicable)'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE change_requests DROP COLUMN IF EXISTS pets_review');
        DB::statement('ALTER TABLE change_requests DROP COLUMN IF EXISTS training_review');
    }
};
