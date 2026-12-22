<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de seguridad (21/12): el captcha (Cloudflare Turnstile) y el antivirus (ClamAV) se encienden desde
 * Panel › Proveedores y claves, sin tocar el servidor. Los dos empiezan apagados.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table platform_providers drop constraint if exists platform_providers_code_check');
        DB::statement("alter table platform_providers add constraint platform_providers_code_check check (code in ('ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'microsoft', 'email', 'captcha', 'antivirus'))");
        DB::statement("insert into platform_providers (code, provider, mode, settings) values ('captcha', 'turnstile', 'test', '{}'::jsonb), ('antivirus', 'clamav', 'test', '{}'::jsonb) on conflict (code) do nothing");
    }

    public function down(): void
    {
        DB::statement("delete from platform_providers where code in ('captcha', 'antivirus')");
        DB::statement('alter table platform_providers drop constraint if exists platform_providers_code_check');
        DB::statement("alter table platform_providers add constraint platform_providers_code_check check (code in ('ai', 'payments', 'einvoice', 'whatsapp', 'esign', 'backups', 'google', 'microsoft', 'email'))");
    }
};
