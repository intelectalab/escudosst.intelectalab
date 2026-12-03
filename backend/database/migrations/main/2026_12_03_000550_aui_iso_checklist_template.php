<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUI RN-AUI-07: plantilla del checklist de la auditoría ISO 45001 (parámetro «audit_checklist_iso_45001»: lista de ítems con su
 * cláusula y requisito). EscudoSST no trae el texto de la norma: la plantilla global empieza vacía; la escribe el administrador de
 * la plataforma (Catálogos) o cada empresa (/aui/checklist-template). Al crear una auditoría ISO 45001 se precarga desde ella.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::connection('platform')->insert(
            "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_reference, source, valid_from, to_confirm)
             select null, 'audit_checklist_iso_45001', '[]', 'json', null, ?, 'M-AUI RN-AUI-07', 'M-AUI', date '2012-04-25', true
              where not exists (select 1 from legal_parameters where company_id is null and key = 'audit_checklist_iso_45001')",
            ['Plantilla del checklist de auditoría ISO 45001: ítems con su cláusula y requisito ([{"clause": "…", "requirement": "…"}]); vacía hasta que se escriba']);
    }

    public function down(): void
    {
        DB::connection('platform')->delete("delete from legal_parameters where company_id is null and key = 'audit_checklist_iso_45001'");
    }
};
