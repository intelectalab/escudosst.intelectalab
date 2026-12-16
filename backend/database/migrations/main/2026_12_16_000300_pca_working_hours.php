<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-PCA RN-PCA-01: el programa necesita al menos min_trainings_per_year temas en horario de trabajo para enviarse a
 * aprobación. Cada tema dice si se dicta en horario de trabajo (por defecto sí: así lo pide la ley para las capacitaciones SST).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table training_program_items add column if not exists during_working_hours boolean not null default true');
    }

    public function down(): void
    {
        DB::statement('alter table training_program_items drop column if exists during_working_hours');
    }
};
