<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Libro de Reclamaciones (M-WEB):
 *  - RN-WEB-23: la prórroga solo se admite antes del vencimiento (el «una sola vez» ya lo controlaba la base). Va en un
 *    disparador propio porque web_complaint_action es de otro rol y el rol dueño no puede reemplazarla.
 *  - §10: los correos «Reclamo por vencer» y «Reclamo vencido sin respuesta» quedan en el historial de la hoja
 *    (due_soon_notified y overdue_notified), lo que además evita enviarlos dos veces.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(self::SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_consumer_complaints_extend_before_due ON public.consumer_complaints;
            DROP FUNCTION IF EXISTS public.trg_consumer_complaints_extend_before_due();
            ALTER TABLE complaint_events DROP CONSTRAINT IF EXISTS complaint_events_event_type_check;
            ALTER TABLE complaint_events ADD CONSTRAINT complaint_events_event_type_check CHECK (event_type IN ('registered', 'acknowledgment_sent', 'officer_notified', 'assigned', 'in_progress', 'extended', 'answered', 'response_sent', 'closed', 'note'));
        SQL);
    }

    public const SQL = <<<'SQL'
ALTER TABLE complaint_events DROP CONSTRAINT IF EXISTS complaint_events_event_type_check;
ALTER TABLE complaint_events ADD CONSTRAINT complaint_events_event_type_check CHECK (event_type IN ('registered', 'acknowledgment_sent', 'officer_notified', 'assigned', 'in_progress', 'extended', 'answered', 'response_sent', 'closed', 'note', 'due_soon_notified', 'overdue_notified'));

-- RN-WEB-23: la prórroga solo antes del vencimiento (el último día del plazo todavía se puede prorrogar).
CREATE OR REPLACE FUNCTION public.trg_consumer_complaints_extend_before_due() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.extended_until IS NOT NULL AND OLD.extended_until IS NULL
     AND (now() AT TIME ZONE 'America/Lima')::date > OLD.response_due_on THEN
    RAISE EXCEPTION 'la prórroga solo se admite antes del vencimiento del plazo' USING ERRCODE = 'check_violation';
  END IF;
  RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS trg_consumer_complaints_extend_before_due ON public.consumer_complaints;
CREATE TRIGGER trg_consumer_complaints_extend_before_due BEFORE UPDATE OF extended_until ON public.consumer_complaints
  FOR EACH ROW EXECUTE FUNCTION public.trg_consumer_complaints_extend_before_due();
SQL;
};
