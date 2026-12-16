<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas de prueba sin verificación en dos pasos (pedido de la dueña del producto, 16/12/2026): se aparta de RN-USR-05
 * solo para los usuarios marcados uno por uno con `php artisan escudo:cuenta-prueba` en el servidor. Nadie lo marca desde
 * la aplicación; cada cambio queda en la bitácora.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(self::SQL);
    }

    public function down(): void
    {
        DB::statement('alter table users drop column if exists mfa_exempt');
    }

    public const SQL = <<<'SQL'
        alter table users add column if not exists mfa_exempt boolean not null default false;
        comment on column users.mfa_exempt is 'Cuenta de prueba: no pide verificación en dos pasos. Solo se marca desde la consola del servidor (escudo:cuenta-prueba).';
        SQL;
};
