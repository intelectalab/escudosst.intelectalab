<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-RIS §12 («KPI % RISST entregado»): entregas firmadas de la versión vigente sobre los trabajadores activos. La ficha no
 * da meta ni umbrales de color: el indicador queda sin ellos.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::connection('platform')->insert(
            "insert into kpi_definitions (company_id, code, name, description, module_code, formula_key, unit, direction, granularity, is_active)
             select null, 'risst_delivered', '% RISST entregado', 'Trabajadores activos con la entrega firmada de la versión vigente del RISST, sobre los trabajadores activos',
                    'RIS', 'risst_delivered_pct', '%', 'higher_better', 'monthly', true
              where not exists (select 1 from kpi_definitions where company_id is null and code = 'risst_delivered')");
    }

    public function down(): void
    {
    }
};
