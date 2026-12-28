<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-ACC ESC-ACC-05: lo que se completa a mano en la ficha de notificación al MTPE (los demás datos salen del sistema en el momento).
 * Una ficha por evento y persona accidentada; data_enc va cifrada porque trae documento, teléfono y domicilio de personas.
 * En una base nueva la tabla ya viene de database/schema_main.sql.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::selectOne("select to_regclass('public.event_sat_sheets') as t")->t === null) {
            DB::transaction(fn () => DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS event_sat_sheets (
  id uuid NOT NULL DEFAULT uuidv7(),
  company_id uuid NOT NULL,
  event_id uuid NOT NULL,
  event_person_id uuid,
  form_number smallint NOT NULL CHECK (form_number BETWEEN 1 AND 4),
  employer_ruc char(11),
  data_enc text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid,
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid,
  deleted_at timestamptz,
  PRIMARY KEY (id),
  CONSTRAINT uq_event_sat_sheets_company_id_id UNIQUE (company_id, id)
);
ALTER TABLE event_sat_sheets OWNER TO escudo_owner;
CREATE UNIQUE INDEX IF NOT EXISTS uq_event_sat_sheets_1 ON event_sat_sheets (company_id, event_id, coalesce(event_person_id, '00000000-0000-0000-0000-000000000000'::uuid)) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_event_sat_sheets_1 ON event_sat_sheets (company_id, employer_ruc, updated_at);
CREATE INDEX IF NOT EXISTS idx_event_sat_sheets_fk_event_person_id ON event_sat_sheets (company_id, event_person_id);
ALTER TABLE event_sat_sheets ADD CONSTRAINT fk_event_sat_sheets_company_id FOREIGN KEY (company_id) REFERENCES companies (id);
ALTER TABLE event_sat_sheets ADD CONSTRAINT fk_event_sat_sheets_event_id FOREIGN KEY (company_id, event_id) REFERENCES sst_events (company_id, id) ON DELETE CASCADE;
ALTER TABLE event_sat_sheets ADD CONSTRAINT fk_event_sat_sheets_event_person_id FOREIGN KEY (company_id, event_person_id) REFERENCES event_people (company_id, id) ON DELETE CASCADE;
ALTER TABLE event_sat_sheets ADD CONSTRAINT fk_event_sat_sheets_created_by FOREIGN KEY (created_by) REFERENCES users (id);
ALTER TABLE event_sat_sheets ADD CONSTRAINT fk_event_sat_sheets_updated_by FOREIGN KEY (updated_by) REFERENCES users (id);
CREATE TRIGGER trg_event_sat_sheets_updated_at BEFORE UPDATE ON event_sat_sheets FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
ALTER TABLE event_sat_sheets ENABLE ROW LEVEL SECURITY;
ALTER TABLE event_sat_sheets FORCE ROW LEVEL SECURITY;
CREATE POLICY rls_event_sat_sheets_company ON event_sat_sheets TO escudo_app USING (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid) WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid);
GRANT SELECT, INSERT, UPDATE ON event_sat_sheets TO escudo_app;
COMMENT ON TABLE event_sat_sheets IS '[ACC] Lo completado a mano en la ficha de notificación al MTPE (D.S. 006-2022-TR); una por evento y persona accidentada';
COMMENT ON COLUMN event_sat_sheets.employer_ruc IS 'empleador de la ficha: sus datos se proponen en la siguiente ficha del mismo RUC';
COMMENT ON COLUMN event_sat_sheets.data_enc IS 'campos del formulario por clave, cifrados; sin diagnóstico ni datos del médico (RN-ACC-10)';
SQL));
        }
    }

    public function down(): void
    {
        DB::statement('drop table if exists event_sat_sheets');
    }
};
