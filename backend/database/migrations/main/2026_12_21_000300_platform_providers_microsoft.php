<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-WEB (RN-WEB-74 / Punto 7): agrega el proveedor «microsoft» (Microsoft 365 / Teams) a platform_providers,
 * apagado por defecto (mode = 'test') hasta que la dueña cargue las credenciales de Azure / Entra ID.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // La lista incluye los códigos que se agregaron después: en una instalación nueva, schema_main.sql ya los trae cargados.
        DB::statement('alter table platform_providers drop constraint if exists platform_providers_code_check');
        DB::statement("alter table platform_providers add constraint platform_providers_code_check check (code in ('ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'microsoft', 'email', 'captcha', 'antivirus'))");
        DB::statement(
            "insert into platform_providers (code, provider, mode, settings) values ('microsoft', 'microsoft', 'test', '{}'::jsonb) on conflict (code) do nothing"
        );
    }

    public function down(): void
    {
        DB::statement("delete from platform_providers where code = 'microsoft'");
        DB::statement('alter table platform_providers drop constraint if exists platform_providers_code_check');
        DB::statement("alter table platform_providers add constraint platform_providers_code_check check (code in ('ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'email'))");
    }
};
