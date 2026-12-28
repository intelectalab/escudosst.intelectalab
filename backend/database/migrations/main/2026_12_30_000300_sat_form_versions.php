<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-ACC RN-ACC-16 y 17: versiones de los formularios del MTPE y revisiones de la norma. Son datos globales: los escribe solo la plataforma.
 * En una base nueva las tablas ya vienen de database/schema_main.sql.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::selectOne("select to_regclass('public.sat_form_versions') as t")->t === null) {
            DB::transaction(fn () => DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS sat_form_versions (
  id uuid NOT NULL DEFAULT uuidv7(),
  version_no integer NOT NULL CHECK (version_no > 1),
  norm text NOT NULL,
  norm_published_on date,
  valid_from date,
  effective_at timestamptz,
  note text,
  content jsonb NOT NULL,
  status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published')),
  created_at timestamptz NOT NULL DEFAULT now(),
  created_by uuid REFERENCES users (id),
  updated_at timestamptz NOT NULL DEFAULT now(),
  updated_by uuid REFERENCES users (id),
  published_at timestamptz,
  published_by uuid REFERENCES users (id),
  PRIMARY KEY (id),
  CONSTRAINT uq_sat_form_versions_version_no UNIQUE (version_no),
  CONSTRAINT ck_sat_form_versions_1 CHECK (status = 'draft' OR (valid_from IS NOT NULL AND effective_at IS NOT NULL AND published_at IS NOT NULL))
);
ALTER TABLE sat_form_versions OWNER TO escudo_owner;
CREATE UNIQUE INDEX IF NOT EXISTS uq_sat_form_versions_draft ON sat_form_versions (status) WHERE status = 'draft';
CREATE TRIGGER trg_sat_form_versions_updated_at BEFORE UPDATE ON sat_form_versions FOR EACH ROW EXECUTE FUNCTION trg_set_updated_at();
GRANT SELECT ON sat_form_versions TO escudo_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON sat_form_versions TO escudo_platform;
COMMENT ON TABLE sat_form_versions IS '[ACC] Versiones de los formularios de notificación al MTPE que publica el Dueño (la 1, del D.S. 006-2022-TR, está en el código); sin datos de empresas';
COMMENT ON COLUMN sat_form_versions.effective_at IS 'momento desde el que rige; una ficha ya notificada usa la versión que regía al notificar';
COMMENT ON COLUMN sat_form_versions.content IS 'formularios, secciones, preguntas y listas de códigos';
CREATE TABLE IF NOT EXISTS sat_form_reviews (
  id uuid NOT NULL DEFAULT uuidv7(),
  outcome text NOT NULL CHECK (outcome IN ('no_change', 'new_norm')),
  note text,
  next_review_on date NOT NULL,
  reviewed_at timestamptz NOT NULL DEFAULT now(),
  reviewed_by uuid REFERENCES users (id),
  PRIMARY KEY (id)
);
ALTER TABLE sat_form_reviews OWNER TO escudo_owner;
CREATE INDEX IF NOT EXISTS idx_sat_form_reviews_1 ON sat_form_reviews (reviewed_at);
GRANT SELECT, INSERT ON sat_form_reviews TO escudo_platform;
COMMENT ON TABLE sat_form_reviews IS '[ACC] Cada vez que el Dueño revisó si salió una norma nueva del formulario del MTPE y cuándo se le recuerda otra vez';
SQL));
        }
    }

    public function down(): void
    {
        DB::statement('drop table if exists sat_form_reviews');
        DB::statement('drop table if exists sat_form_versions');
    }
};
