<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Primeros pasos de la plataforma: pasos que el Dueño marcó a mano. En una base nueva la tabla ya viene de database/schema_main.sql. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::selectOne("select to_regclass('public.platform_setup_marks') as t")->t === null) {
            DB::transaction(fn () => DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS platform_setup_marks (
  step text NOT NULL CHECK (step ~ '^[a-z][a-z_]{1,39}$'),
  marked_at timestamptz NOT NULL DEFAULT now(),
  marked_by uuid REFERENCES users (id),
  PRIMARY KEY (step)
);
ALTER TABLE platform_setup_marks OWNER TO escudo_owner;
GRANT SELECT, INSERT, DELETE ON platform_setup_marks TO escudo_platform;
COMMENT ON TABLE platform_setup_marks IS '[SUS] Primeros pasos de la plataforma que el Dueño marcó a mano como hechos; sin datos de empresas';
SQL));
        }
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_setup_marks');
    }
};
