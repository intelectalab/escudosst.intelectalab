<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Turnos guardados con «MON-FRI» pasan a «Lun-Vie» en cada empresa. La migración del 17/12 cambió el valor por
 * defecto, pero su update no veía filas por la protección por empresa (RLS forzada): aquí se recorre empresa por empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            DB::connection('pgsql')->transaction(function () use ($c) {
                DB::connection('pgsql')->select("select set_config('app.company_id', ?, true)", [$c->id]);
                DB::connection('pgsql')->update("update work_shifts set days_pattern = 'Lun-Vie' where days_pattern = 'MON-FRI'");
            });
        }
    }

    public function down(): void
    {
        // Sin vuelta atrás: «Lun-Vie» es el valor que lee el cálculo de horas-hombre.
    }
};
