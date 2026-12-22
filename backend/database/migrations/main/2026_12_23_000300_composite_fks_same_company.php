<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de seguridad (22/12): las referencias de estas tablas de empresa apuntaban solo al id (las FK se comprueban sin
 * RLS), así que se podía guardar el id de una fila de otra empresa. Ahora la FK es compuesta (company_id, id), como en el
 * resto del esquema, y las líneas de un traslado de presupuesto deben ser del mismo presupuesto.
 *  - budget_transfers.from_line_id / to_line_id → budget_lines de la misma empresa y del mismo presupuesto.
 *  - ppe_replacement_requests.worker_id, ppe_item_id, ppe_delivery_id, new_delivery_id → misma empresa.
 *  - risst_deliveries.contractor_worker_id → misma empresa.
 * Se crean NOT VALID (se exigen a las filas nuevas o cambiadas) y luego se intenta validar lo que ya existe; si una fila
 * antigua no cumple, la FK queda sin validar y la migración sigue (revisar con: select conname from pg_constraint where not convalidated).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** [tabla, nombre, columnas, tabla destino, columnas destino] */
    private const FKS = [
        ['budget_transfers', 'fk_budget_transfers_from_line_company', 'company_id, from_line_id', 'budget_lines', 'company_id, id'],
        ['budget_transfers', 'fk_budget_transfers_to_line_company', 'company_id, to_line_id', 'budget_lines', 'company_id, id'],
        ['budget_transfers', 'fk_budget_transfers_from_line_budget', 'budget_id, from_line_id', 'budget_lines', 'budget_id, id'],
        ['budget_transfers', 'fk_budget_transfers_to_line_budget', 'budget_id, to_line_id', 'budget_lines', 'budget_id, id'],
        ['ppe_replacement_requests', 'fk_ppe_replacement_requests_worker_company', 'company_id, worker_id', 'workers', 'company_id, id'],
        ['ppe_replacement_requests', 'fk_ppe_replacement_requests_item_company', 'company_id, ppe_item_id', 'ppe_items', 'company_id, id'],
        ['ppe_replacement_requests', 'fk_ppe_replacement_requests_delivery_company', 'company_id, ppe_delivery_id', 'ppe_deliveries', 'company_id, id'],
        ['ppe_replacement_requests', 'fk_ppe_replacement_requests_new_delivery_company', 'company_id, new_delivery_id', 'ppe_deliveries', 'company_id, id'],
        ['risst_deliveries', 'fk_risst_deliveries_contractor_worker_company', 'company_id, contractor_worker_id', 'contractor_workers', 'company_id, id'],
    ];

    public function up(): void
    {
        foreach (self::FKS as [$t, $name]) {
            DB::statement("alter table {$t} drop constraint if exists {$name}");
        }
        DB::statement('alter table budget_lines drop constraint if exists uq_budget_lines_budget_id_id');
        DB::statement('alter table budget_lines add constraint uq_budget_lines_budget_id_id unique (budget_id, id)');
        foreach (self::FKS as [$t, $name, $cols, $ref, $refCols]) {
            DB::statement("alter table {$t} add constraint {$name} foreign key ({$cols}) references {$ref} ({$refCols}) not valid");
        }
        foreach (self::FKS as [$t, $name]) {
            try {
                DB::statement("alter table {$t} validate constraint {$name}");
            } catch (QueryException) {
                // Hay filas antiguas que no cumplen: la FK ya protege lo nuevo; las antiguas se revisan a mano.
            }
        }
    }

    public function down(): void
    {
        foreach (self::FKS as [$t, $name]) {
            DB::statement("alter table {$t} drop constraint if exists {$name}");
        }
        DB::statement('alter table budget_lines drop constraint if exists uq_budget_lines_budget_id_id');
    }
};
