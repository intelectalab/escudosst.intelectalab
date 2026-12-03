<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-VTA pasarela de pagos y comprobantes de la empresa vendedora (RN-VTA-04 a 09 y 17, SCR-VTA-10 y 11):
 *  - payment_gateways: las llaves secretas se guardan cifradas por la aplicación en secrets_enc y las columnas
 *    secret_key_ref y webhook_secret_ref apuntan a ellas (app-encrypted://payment_gateways/secrets_enc#…); además
 *    el último webhook recibido, el último error y las firmas inválidas seguidas (aviso al superar el umbral).
 *  - sales_documents: reintentos ante error de envío al proveedor (cuántos, cuándo el siguiente y el último error).
 *  - sales_document_series: series de la empresa vendedora (boleta B…, factura F…, nota de crédito de cada una) con su
 *    correlativo y el proveedor de comprobantes que las emite («manual» mientras no se elija uno).
 *  - Parámetros webhook_invalid_signature_threshold y vta_reconcile_after_minutes (valores referenciales a confirmar).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const PARAMS = [
        ['webhook_invalid_signature_threshold', '5', 'firmas', 'Firmas inválidas seguidas en el webhook de la pasarela a partir de las cuales se avisa al administrador de cuenta', 'M-VTA §10', 'M-VTA'],
        ['vta_reconcile_after_minutes', '30', 'minutos', 'Minutos sin webhook tras los cuales se consulta a la pasarela un pedido pendiente de pago (conciliación)', 'M-VTA RN-VTA-09', 'M-VTA'],
    ];

    public function up(): void
    {
        DB::statement('ALTER TABLE payment_gateways ADD COLUMN IF NOT EXISTS secrets_enc text');
        DB::statement('ALTER TABLE payment_gateways ADD COLUMN IF NOT EXISTS last_webhook_at timestamptz');
        DB::statement('ALTER TABLE payment_gateways ADD COLUMN IF NOT EXISTS last_error text');
        DB::statement('ALTER TABLE payment_gateways ADD COLUMN IF NOT EXISTS invalid_signature_count integer NOT NULL DEFAULT 0');
        DB::statement("COMMENT ON COLUMN payment_gateways.secrets_enc IS '[VTA] llave secreta y secreto del webhook cifrados por la aplicación (RN-VTA-04); secret_key_ref y webhook_secret_ref apuntan aquí'");
        DB::statement("COMMENT ON COLUMN payment_gateways.invalid_signature_count IS '[VTA] webhooks seguidos con firma inválida (vuelve a 0 con una firma válida)'");
        // docs/13 DA-24: «PaymentGateway con simulador fake» mientras no se elija la pasarela; solo en modo de pruebas.
        DB::statement('ALTER TABLE payment_gateways DROP CONSTRAINT IF EXISTS payment_gateways_provider_check');
        DB::statement("ALTER TABLE payment_gateways ADD CONSTRAINT payment_gateways_provider_check CHECK (provider IN ('culqi', 'niubiz', 'izipay', 'mercadopago', 'fake'))");
        DB::statement('ALTER TABLE payment_gateways DROP CONSTRAINT IF EXISTS ck_payment_gateways_fake_test');
        DB::statement("ALTER TABLE payment_gateways ADD CONSTRAINT ck_payment_gateways_fake_test CHECK (provider <> 'fake' OR mode = 'test')");
        DB::statement('ALTER TABLE payment_transactions DROP CONSTRAINT IF EXISTS payment_transactions_provider_check');
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_provider_check CHECK (provider IN ('culqi', 'niubiz', 'izipay', 'mercadopago', 'fake'))");

        DB::statement('ALTER TABLE sales_documents ADD COLUMN IF NOT EXISTS retry_count integer NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE sales_documents ADD COLUMN IF NOT EXISTS next_retry_at timestamptz');
        DB::statement('ALTER TABLE sales_documents ADD COLUMN IF NOT EXISTS last_error text');
        DB::statement("COMMENT ON COLUMN sales_documents.next_retry_at IS '[VTA] siguiente reintento automático tras un error de envío al proveedor'");

        DB::statement(<<<'SQL'
create table if not exists sales_document_series (
    id uuid not null default uuidv7(),
    company_id uuid not null references companies (id),
    document_type text not null check (document_type in ('receipt', 'invoice', 'credit_note')),
    for_document_type text check (for_document_type in ('receipt', 'invoice')),
    series text not null,
    next_number integer not null default 1,
    provider text not null default 'manual',
    is_active boolean not null default true,
    created_at timestamptz not null default now(),
    created_by uuid references users (id),
    updated_at timestamptz not null default now(),
    updated_by uuid references users (id),
    deleted_at timestamptz,
    primary key (id),
    constraint uq_sales_document_series_company_id_id unique (company_id, id),
    constraint ck_sales_document_series_1 check (series ~ '^[BF][A-Z0-9]{3}$'),
    constraint ck_sales_document_series_2 check (next_number > 0),
    constraint ck_sales_document_series_3 check ((document_type = 'credit_note') = (for_document_type is not null)),
    constraint ck_sales_document_series_4 check (left(series, 1) = case coalesce(for_document_type, document_type) when 'invoice' then 'F' else 'B' end)
)
SQL);
        DB::statement("COMMENT ON TABLE sales_document_series IS '[VTA] Series de comprobantes de la empresa vendedora (su RUC, no el de EscudoSST) con su correlativo y el proveedor que las emite (manual mientras no se elija uno)'");
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS uq_sales_document_series_1 ON sales_document_series (company_id, document_type, series) WHERE deleted_at IS NULL');
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS uq_sales_document_series_2 ON sales_document_series (company_id, document_type, coalesce(for_document_type, '')) WHERE is_active AND deleted_at IS NULL");
        DB::statement('DROP TRIGGER IF EXISTS trg_sales_document_series_updated_at ON sales_document_series');
        DB::statement('CREATE TRIGGER trg_sales_document_series_updated_at BEFORE UPDATE ON sales_document_series FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at()');
        DB::statement('ALTER TABLE sales_document_series ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE sales_document_series FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS rls_sales_document_series_company ON sales_document_series');
        DB::statement("CREATE POLICY rls_sales_document_series_company ON sales_document_series TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid)");
        DB::statement('GRANT SELECT, INSERT, UPDATE ON sales_document_series TO escudo_app');

        foreach (self::PARAMS as [$key, $value, $unit, $desc, $ref, $source]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_reference, source, valid_from, to_confirm)
                 select null, ?, ?, 'integer', ?, ?, ?, ?, date '2012-04-25', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ? and deleted_at is null)",
                [$key, $value, $unit, $desc, $ref, $source, $key]
            );
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS sales_document_series');
        foreach (['retry_count', 'next_retry_at', 'last_error'] as $c) {
            DB::statement("ALTER TABLE sales_documents DROP COLUMN IF EXISTS {$c}");
        }
        foreach (['secrets_enc', 'last_webhook_at', 'last_error', 'invalid_signature_count'] as $c) {
            DB::statement("ALTER TABLE payment_gateways DROP COLUMN IF EXISTS {$c}");
        }
        DB::connection('platform')->delete("delete from legal_parameters where company_id is null and key in ('webhook_invalid_signature_threshold', 'vta_reconcile_after_minutes')");
    }
};
