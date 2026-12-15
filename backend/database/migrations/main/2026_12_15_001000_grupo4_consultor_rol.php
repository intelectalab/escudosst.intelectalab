<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M-CON §5 y SCR-CON-04: la asignación del consultor a la empresa cliente guarda su rol en esa empresa (role_code). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table consultant_assignments add column if not exists role_code text not null default 'consultant'");
    }

    public function down(): void
    {
        DB::statement('alter table consultant_assignments drop column if exists role_code');
    }
};
