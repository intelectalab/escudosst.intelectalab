<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-FOT:
 * - RN-FOT-08: el token del QR se puede rotar (credentials.token_rotation); el QR impreso antes deja de valer y hay que reimprimir.
 * - SCR-FOT-02: el requisito que vence primero se guarda al evaluar el fotocheck (credentials.first_expiring_requirement).
 * - RN-FOT-13: requisitos que aún no se cumplen pero están dentro de sus días de gracia (credentials.observations): el
 *   fotocheck queda «habilitado con observación» hasta que termine la gracia.
 * M-EMO RN-EMO-09: los enlaces firmados de archivos médicos duran medical_signed_url_ttl minutos. La ficha nombra el parámetro
 * sin valor: nace «por confirmar» con 10 (el mismo valor del enlace firmado general signed_url_ttl).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE credentials ADD COLUMN IF NOT EXISTS token_rotation integer NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE credentials ADD COLUMN IF NOT EXISTS first_expiring_requirement text');
        DB::statement('ALTER TABLE credentials ADD COLUMN IF NOT EXISTS observations jsonb');
        DB::statement("COMMENT ON COLUMN credentials.token_rotation IS '[FOT] RN-FOT-08: veces que se cambió el token del QR (el anterior deja de valer)'");
        DB::statement("COMMENT ON COLUMN credentials.first_expiring_requirement IS '[FOT] SCR-FOT-02: requisito que vence primero, con su fecha (sin datos médicos)'");
        DB::statement("COMMENT ON COLUMN credentials.observations IS '[FOT] RN-FOT-13: requisitos pendientes dentro de su periodo de gracia (habilitado con observación)'");
        DB::connection('platform')->insert(
            "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_reference, source, valid_from, to_confirm)
             select null, 'medical_signed_url_ttl', '10', 'integer', 'minutos', 'Minutos que dura un enlace firmado para abrir un archivo médico', 'M-EMO RN-EMO-09', 'M-EMO', date '2012-04-25', true
              where not exists (select 1 from legal_parameters where company_id is null and key = 'medical_signed_url_ttl')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE credentials DROP COLUMN IF EXISTS token_rotation');
        DB::statement('ALTER TABLE credentials DROP COLUMN IF EXISTS first_expiring_requirement');
        DB::statement('ALTER TABLE credentials DROP COLUMN IF EXISTS observations');
    }
};
