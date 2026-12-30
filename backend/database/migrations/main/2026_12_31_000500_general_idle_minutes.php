<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Minutos sin uso para cerrar la sesión, valor general de la plataforma (Panel › Catálogos globales › Parámetros legales).
 * Nacen «por definir»: mientras el Dueño no ponga un número rige el del servidor (escudo.auth.idle_minutes e
 * idle_minutes_medical). El ajuste propio de cada empresa sigue mandando sobre el general.
 */
return new class extends Migration
{
    private const PARAMS = [
        ['idle_minutes', 'Minutos sin uso para cerrar la sesión (valor interno)'],
        ['idle_minutes_medical', 'Minutos sin uso para cerrar la sesión de médicos y personal de salud (valor interno)'],
    ];

    public function up(): void
    {
        foreach (self::PARAMS as [$key, $desc]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, source, valid_from, to_confirm)
                 select null, ?, 'por_definir', 'integer', 'minutos', ?, 'docs/10 §5', date '2012-04-25', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ?)",
                [$key, $desc, $key]
            );
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete('delete from legal_parameters where company_id is null and key in (?, ?)', array_column(self::PARAMS, 0));
    }
};
