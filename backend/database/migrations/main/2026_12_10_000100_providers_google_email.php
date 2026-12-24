<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Panel › Proveedores y claves acepta «google» (Google Calendar de la agenda de demos y llave de Places para las reseñas)
 * y «email» (correo saliente por Elastic Email u otro SMTP). Lo cargado ahí manda sobre las variables del servidor;
 * sin cargar, todo sigue con GOOGLE_* y MAIL_*.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        // La lista incluye los códigos que se agregaron después: en una instalación nueva, schema_main.sql ya los trae cargados.
        DB::statement('ALTER TABLE platform_providers DROP CONSTRAINT IF EXISTS platform_providers_code_check');
        DB::statement("ALTER TABLE platform_providers ADD CONSTRAINT platform_providers_code_check CHECK (code IN ('ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'microsoft', 'email', 'captcha', 'antivirus'))");
        DB::statement("INSERT INTO platform_providers (code) VALUES ('google'), ('email') ON CONFLICT (code) DO NOTHING");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM platform_providers WHERE code IN ('google', 'email')");
        DB::statement('ALTER TABLE platform_providers DROP CONSTRAINT IF EXISTS platform_providers_code_check');
        DB::statement("ALTER TABLE platform_providers ADD CONSTRAINT platform_providers_code_check CHECK (code IN ('ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups'))");
    }
};
