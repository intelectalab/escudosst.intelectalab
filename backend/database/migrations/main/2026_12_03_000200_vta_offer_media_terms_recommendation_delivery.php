<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-VTA SCR-VTA-03: imagen y política de reembolso de la oferta (se muestran en el catálogo público).
 * M-VTA SCR-VTA-16 / RN-VTA-19: el pedido del catálogo guarda cuándo el comprador aceptó los términos de la compra.
 * M-AUL RN-AUL-29/30 y §10 «Curso recomendado»: la recomendación guarda por qué canales salió (channels_sent, de la ficha)
 * y el último intento de entrega por correo o WhatsApp; el trabajador puede darse de baja de las recomendaciones que no son
 * de capacitación obligatoria (el participante externo se da de baja retirando su consentimiento de publicidad).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE course_offers ADD COLUMN IF NOT EXISTS image_file_id uuid');
        DB::statement('ALTER TABLE course_offers ADD COLUMN IF NOT EXISTS refund_policy text');
        DB::statement("DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_course_offers_image_file_id') THEN
              ALTER TABLE course_offers ADD CONSTRAINT fk_course_offers_image_file_id FOREIGN KEY (company_id, image_file_id) REFERENCES files (company_id, id);
            END IF;
          END $$");
        DB::statement("COMMENT ON COLUMN course_offers.image_file_id IS '[VTA] Imagen del curso en el catálogo público (SCR-VTA-03)'");
        DB::statement("COMMENT ON COLUMN course_offers.refund_policy IS '[VTA] Política de reembolso que la empresa muestra en la ficha pública (SCR-VTA-03/15)'");

        DB::statement('ALTER TABLE orders ADD COLUMN IF NOT EXISTS terms_accepted_at timestamptz');
        DB::statement("COMMENT ON COLUMN orders.terms_accepted_at IS '[VTA] Aceptación de los términos de la compra en el carrito (SCR-VTA-16, RN-VTA-19)'");

        DB::statement('ALTER TABLE course_recommendations ADD COLUMN IF NOT EXISTS channels_sent text[]');
        DB::statement('ALTER TABLE course_recommendations ADD COLUMN IF NOT EXISTS delivery_attempted_at timestamptz');
        DB::statement('ALTER TABLE course_recommendations ADD COLUMN IF NOT EXISTS delivery_note text');
        DB::statement("COMMENT ON COLUMN course_recommendations.channels_sent IS '[AUL] Canales por los que salió la recomendación además del portal (email, whatsapp)'");
        DB::statement("COMMENT ON COLUMN course_recommendations.delivery_attempted_at IS '[AUL] Último intento de entrega por correo o WhatsApp'");
        DB::statement("COMMENT ON COLUMN course_recommendations.delivery_note IS '[AUL] Por qué no salió por correo o WhatsApp (sin consentimiento, de baja, sin contacto, error del proveedor)'");
        DB::statement("CREATE INDEX IF NOT EXISTS idx_course_recommendations_delivery ON course_recommendations (company_id, sent_at)
                        WHERE channel IN ('email', 'whatsapp') AND delivery_attempted_at IS NULL AND deleted_at IS NULL");

        DB::statement('ALTER TABLE workers ADD COLUMN IF NOT EXISTS recommendation_opt_out_at timestamptz');
        DB::statement("COMMENT ON COLUMN workers.recommendation_opt_out_at IS '[AUL] Se dio de baja de las recomendaciones de cursos por correo o WhatsApp (RN-AUL-30: no aplica a la capacitación obligatoria)'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE workers DROP COLUMN IF EXISTS recommendation_opt_out_at');
        DB::statement('DROP INDEX IF EXISTS idx_course_recommendations_delivery');
        DB::statement('ALTER TABLE course_recommendations DROP COLUMN IF EXISTS delivery_note, DROP COLUMN IF EXISTS delivery_attempted_at, DROP COLUMN IF EXISTS channels_sent');
        DB::statement('ALTER TABLE orders DROP COLUMN IF EXISTS terms_accepted_at');
        DB::statement('ALTER TABLE course_offers DROP CONSTRAINT IF EXISTS fk_course_offers_image_file_id');
        DB::statement('ALTER TABLE course_offers DROP COLUMN IF EXISTS refund_policy, DROP COLUMN IF EXISTS image_file_id');
    }
};
