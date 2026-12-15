<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 5 · SCR-WEB-47: métricas por edición del boletín (aperturas y clics). El correo sale por
 * SMTP, así que no se depende de un webhook del proveedor: cada entrega lleva una imagen de seguimiento y sus enlaces pasan
 * por una redirección firmada. Se guarda solo la primera apertura y el primer clic de cada entrega (sin IP ni navegador).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table newsletter_deliveries add column if not exists opened_at timestamptz');
        DB::statement('alter table newsletter_deliveries add column if not exists clicked_at timestamptz');
        DB::statement('grant update (opened_at, clicked_at) on newsletter_deliveries to escudo_platform');
    }

    public function down(): void
    {
        DB::statement('alter table newsletter_deliveries drop column if exists clicked_at');
        DB::statement('alter table newsletter_deliveries drop column if exists opened_at');
    }
};
