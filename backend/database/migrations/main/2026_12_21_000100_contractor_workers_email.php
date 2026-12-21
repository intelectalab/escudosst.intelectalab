<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-CAP §10: correo electrónico opcional del trabajador de contratista (cifrado en aplicación),
 * para avisarle por correo cuando se valida o anula un certificado de capacitación.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table contractor_workers add column if not exists email text');
        DB::statement("comment on column contractor_workers.email is '[CIFRADO EN APLICACIÓN]'");
    }

    public function down(): void
    {
        DB::statement('alter table contractor_workers drop column if exists email');
    }
};
