<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Turnos: el patrón de días por defecto queda en español («Lun-Vie»), que es como lo lee el cálculo de horas-hombre
 * sugeridas (EST). Los turnos guardados con «MON-FRI» pasan a «Lun-Vie».
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table work_shifts alter column days_pattern set default 'Lun-Vie'");
        DB::statement("update work_shifts set days_pattern = 'Lun-Vie' where days_pattern = 'MON-FRI'");
    }

    public function down(): void
    {
        DB::statement("alter table work_shifts alter column days_pattern set default 'MON-FRI'");
    }
};
