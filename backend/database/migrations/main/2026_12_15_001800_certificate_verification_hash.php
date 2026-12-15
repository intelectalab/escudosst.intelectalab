<?php

use App\Modules\CAP\CertificateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * RN-CAP-07: el código de verificación del QR del certificado se guarda solo como huella (hash).
 * - verification_hash: huella del código que se calcula con la clave del servidor (CertificateCode::for).
 * - legacy_verification_hash: huella del código aleatorio de los certificados emitidos antes de este cambio,
 *   para que los QR ya impresos sigan verificándose.
 * - Un trigger convierte cualquier verification_code que llegue en su huella y deja la columna vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table training_certificates add column if not exists verification_hash bytea');
        DB::statement('alter table training_certificates add column if not exists legacy_verification_hash bytea');
        DB::statement('alter table training_certificates alter column verification_code drop not null');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION trg_certificate_verification_hash() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.verification_code IS NOT NULL THEN
                NEW.verification_hash := sha256(convert_to(upper(NEW.verification_code), 'UTF8'));
                NEW.verification_code := NULL;
              END IF;
              RETURN NEW;
            END $$
            SQL);
        DB::statement('drop trigger if exists trg_training_certificates_verification_hash on training_certificates');
        DB::statement('CREATE TRIGGER trg_training_certificates_verification_hash BEFORE INSERT OR UPDATE OF verification_code ON training_certificates FOR EACH ROW EXECUTE FUNCTION trg_certificate_verification_hash()');

        // Los certificados ya emitidos: huella del código impreso y huella del código nuevo (el dueño salta RLS solo aquí).
        DB::statement('alter table training_certificates no force row level security');
        DB::update("update training_certificates set legacy_verification_hash = sha256(convert_to(upper(verification_code), 'UTF8')) where verification_code is not null");
        foreach (DB::select('select id from training_certificates where verification_hash is null') as $r) {
            DB::update('update training_certificates set verification_code = ? where id = ?', [CertificateCode::for($r->id), $r->id]);
        }
        DB::statement('alter table training_certificates force row level security');

        DB::statement('drop index if exists uq_training_certificates_2');
        DB::statement('create unique index if not exists uq_training_certificates_verification_hash on training_certificates (verification_hash)');
        DB::statement('create index if not exists ix_training_certificates_legacy_verification_hash on training_certificates (legacy_verification_hash) where legacy_verification_hash is not null');
        DB::statement("comment on column training_certificates.verification_code IS 'siempre vacío: el código del QR no se guarda (RN-CAP-07); el trigger lo pasa a verification_hash'");
        DB::statement("comment on column training_certificates.verification_hash IS 'huella SHA-256 del código del QR (se calcula con la clave del servidor a partir del id)'");
        DB::statement("comment on column training_certificates.legacy_verification_hash IS 'huella del código aleatorio impreso antes del 15/12/2026 (los QR viejos siguen sirviendo)'");
        DB::statement("comment on column certificate_verifications.queried_code IS 'solo los 4 primeros caracteres del código consultado (el código completo no se guarda)'");
        // La consulta pública es SECURITY DEFINER de escudo_definer: si el rol dueño no puede reemplazarla, se aplica
        // como superusuario database/definer/2026_12_15_public_verify_certificate.sql (hasta entonces los QR no se verifican).
        try {
            DB::transaction(fn () => DB::unprepared((string) file_get_contents(database_path('definer/2026_12_15_public_verify_certificate.sql'))));
        } catch (Throwable) {
            fwrite(STDERR, "Aviso: aplicar como superusuario database/definer/2026_12_15_public_verify_certificate.sql (verificación de certificados).\n");
        }
    }

    public function down(): void
    {
        // Sin vuelta atrás: los códigos en claro ya no existen.
    }
};
