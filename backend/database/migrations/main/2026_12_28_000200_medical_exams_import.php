<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** ESC-EMO-05: la carga de resultados de una clínica queda en bulk_imports sin guardar el Excel, porque trae datos clínicos. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE bulk_imports DROP CONSTRAINT IF EXISTS bulk_imports_import_type_check;
ALTER TABLE bulk_imports ADD CONSTRAINT bulk_imports_import_type_check CHECK (import_type IN ('workers', 'assignments', 'trainings', 'man_hours', 'ppe_deliveries', 'questions', 'external_learners', 'position_training_requirements', 'medical_exams', 'other'));
ALTER TABLE bulk_imports ALTER COLUMN file_id DROP NOT NULL;
ALTER TABLE bulk_imports DROP CONSTRAINT IF EXISTS ck_bulk_imports_file;
ALTER TABLE bulk_imports ADD CONSTRAINT ck_bulk_imports_file CHECK ((import_type = 'medical_exams') = (file_id IS NULL));
COMMENT ON COLUMN bulk_imports.file_id IS 'archivo subido; vacío en medical_exams: el Excel de la clínica trae datos clínicos y no se guarda (options lleva su nombre y su huella)';
SQL);
    }

    public function down(): void
    {
        // Solo se puede volver atrás si no hay cargas médicas: no tienen archivo y no caben en la regla anterior.
        DB::unprepared(<<<'SQL'
ALTER TABLE bulk_imports DROP CONSTRAINT IF EXISTS ck_bulk_imports_file;
ALTER TABLE bulk_imports ALTER COLUMN file_id SET NOT NULL;
ALTER TABLE bulk_imports DROP CONSTRAINT IF EXISTS bulk_imports_import_type_check;
ALTER TABLE bulk_imports ADD CONSTRAINT bulk_imports_import_type_check CHECK (import_type IN ('workers', 'assignments', 'trainings', 'man_hours', 'ppe_deliveries', 'questions', 'external_learners', 'position_training_requirements', 'other'));
SQL);
    }
};
