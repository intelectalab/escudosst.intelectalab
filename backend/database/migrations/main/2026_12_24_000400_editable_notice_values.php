<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Valores que el Dueño cambia en Panel › Catálogos globales › Parámetros legales sin tocar el código:
 *  - aul_idle_minutes (5): general para todas; cada empresa puede poner el suyo (Ajustes del Aula virtual).
 *  - sus.idle_company_days (14): solo del panel, desde cuándo avisar que una empresa no entra.
 * Además, cuándo confirmó el Dueño el precio de cada plan (al guardar el plan).
 */
return new class extends Migration
{
    private const PARAMS = [
        ['aul_idle_minutes', '5', 'minutos', 'Minutos sin actividad en una lección del aula virtual tras los que se deja de contar el tiempo (valor interno)', 'M-AUL RN-AUL-07', 'M-AUL'],
        ['sus.idle_company_days', '14', 'días', 'Días sin que nadie de una empresa entre al sistema para avisarlo en el inicio del panel (valor interno)', null, 'M-SUS'],
    ];

    public function up(): void
    {
        DB::statement('alter table plans add column if not exists price_confirmed_at timestamptz');
        foreach (self::PARAMS as [$key, $value, $unit, $desc, $ref, $source]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_reference, source, valid_from, to_confirm)
                 select null, ?, ?, 'integer', ?, ?, ?, ?, date '2012-04-25', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ?)",
                [$key, $value, $unit, $desc, $ref, $source, $key]
            );
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from legal_parameters where company_id is null and key in (?, ?)', array_column(self::PARAMS, 0));
        DB::statement('alter table plans drop column if exists price_confirmed_at');
    }
};
