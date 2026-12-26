<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** ESC-API-05: los lotes de trabajadores que envía otro sistema por la API quedan en bulk_imports sin archivo (options.api_client_id). */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE bulk_imports DROP CONSTRAINT IF EXISTS ck_bulk_imports_file;
ALTER TABLE bulk_imports ADD CONSTRAINT ck_bulk_imports_file CHECK ((import_type = 'medical_exams' OR jsonb_exists(options, 'api_client_id')) = (file_id IS NULL));
COMMENT ON COLUMN bulk_imports.file_id IS 'archivo subido; vacío en medical_exams (el Excel de la clínica trae datos clínicos y no se guarda: options lleva su nombre y su huella) y en los lotes de la API (options.api_client_id)';
SQL);
    }

    public function down(): void
    {
        // Solo se puede volver atrás si no hay lotes de la API: no tienen archivo y no caben en la regla anterior.
        DB::unprepared(<<<'SQL'
ALTER TABLE bulk_imports DROP CONSTRAINT IF EXISTS ck_bulk_imports_file;
ALTER TABLE bulk_imports ADD CONSTRAINT ck_bulk_imports_file CHECK ((import_type = 'medical_exams') = (file_id IS NULL));
COMMENT ON COLUMN bulk_imports.file_id IS 'archivo subido; vacío en medical_exams: el Excel de la clínica trae datos clínicos y no se guarda (options lleva su nombre y su huella)';
SQL);
    }
};
