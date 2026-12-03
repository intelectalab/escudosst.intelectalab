<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-OFF RN-OFF-04 (§5 devices.local_key_version): los datos locales se cifran con una llave derivada de la sesión. El servidor
 * entrega a la sesión autenticada el material de la llave del dispositivo según su versión; al revocar el dispositivo la
 * versión sube y el material anterior deja de servir.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table devices add column if not exists local_key_version integer not null default 1');
        DB::statement("comment on column devices.local_key_version is 'versión de la llave local derivada de la sesión (RN-OFF-04)'");
    }

    public function down(): void
    {
        DB::statement('alter table devices drop column if exists local_key_version');
    }
};
