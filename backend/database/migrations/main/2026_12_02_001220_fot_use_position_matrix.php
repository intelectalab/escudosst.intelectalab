<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-FOT RN-FOT-10: un tipo de fotocheck puede tomar sus requisitos de capacitación de la matriz por cargo de CAP
 * (use_position_matrix): cada tema obligatorio del cargo del trabajador se evalúa como requisito bloqueante.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE credential_types ADD COLUMN IF NOT EXISTS use_position_matrix boolean NOT NULL DEFAULT false');
        DB::statement("COMMENT ON COLUMN credential_types.use_position_matrix IS '[FOT] RN-FOT-10: los temas obligatorios de la matriz de capacitación del cargo también son requisitos del fotocheck'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE credential_types DROP COLUMN IF EXISTS use_position_matrix');
    }
};
