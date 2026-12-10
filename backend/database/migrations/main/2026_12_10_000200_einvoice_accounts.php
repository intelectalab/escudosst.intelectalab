<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * M-VTA RN-VTA-17 (docs/09 §13): cuenta del proveedor de comprobantes electrónicos (OSE/PSE) de cada empresa vendedora.
 * Por ahora solo Nubefact (ruta propia de la empresa y token, cifrado por la aplicación). Mientras el proveedor no se
 * habilite en el servidor (VTA_NUBEFACT_ENABLED), los comprobantes se siguen emitiendo a mano: la cuenta solo se guarda.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
create table if not exists einvoice_accounts (
    company_id uuid not null references companies (id),
    provider text not null default 'nubefact' check (provider in ('nubefact')),
    api_url text,
    token_enc text,
    created_at timestamptz not null default now(),
    updated_at timestamptz not null default now(),
    updated_by uuid references users (id),
    primary key (company_id),
    constraint ck_einvoice_accounts_url check (api_url is null or api_url ~ '^https://')
)
SQL);
        DB::statement("COMMENT ON TABLE einvoice_accounts IS '[VTA] Cuenta del proveedor de comprobantes electrónicos de la empresa vendedora (ruta y token; el token cifrado por la aplicación)'");
        DB::statement("COMMENT ON COLUMN einvoice_accounts.token_enc IS '[CIFRADO EN APLICACIÓN] token del proveedor de comprobantes'");
        DB::statement('ALTER TABLE einvoice_accounts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE einvoice_accounts FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS rls_einvoice_accounts_company ON einvoice_accounts');
        DB::statement("CREATE POLICY rls_einvoice_accounts_company ON einvoice_accounts TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid)");
        DB::statement('GRANT SELECT, INSERT, UPDATE ON einvoice_accounts TO escudo_app');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS einvoice_accounts');
    }
};
