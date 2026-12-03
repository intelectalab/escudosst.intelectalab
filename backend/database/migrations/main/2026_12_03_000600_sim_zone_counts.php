<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M-SIM SCR-SIM-02: conteo de personas por zona segura durante el simulacro ([{zone, count}]). Las zonas son los puntos de
 * reunión del mapa de riesgos vigente de la sede (M-MAP) o las que anote el supervisor.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table drills add column if not exists zone_counts jsonb');
        DB::statement("comment on column drills.zone_counts is '[SIM] Conteo por zona segura en la ejecución (SCR-SIM-02): [{zone, count}]'");
    }

    public function down(): void
    {
        DB::statement('alter table drills drop column if exists zone_counts');
    }
};
