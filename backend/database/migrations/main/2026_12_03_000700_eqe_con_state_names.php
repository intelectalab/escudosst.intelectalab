<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en las fichas (§9):
 *  - M-EQE: emergency_equipment «operational ↔ observed; operational → out_of_service → operational; → retired».
 *    needs_maintenance pasa a observed. «Inspección vencida» (RN-EQE-02) no es un estado de la ficha: queda como marca
 *    inspection_overdue (semáforo de inspección mensual, SCR-EQE-01) que fija la revisión diaria y borra la inspección.
 *  - M-CON: client_invitations «sent → accepted / expired / revoked» (cancelled pasa a revoked; declined no se usaba)
 *    y consultant_assignments «active → ended» (revoked pasa a ended).
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, array $values, array $renames): void
    {
        DB::transaction(function () use ($table, $values, $renames) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($renames as $from => $to) {
                DB::statement("update {$table} set status = ? where status = ?", [$to, $from]);
            }
            if ($table === 'emergency_equipment') {
                DB::statement("update emergency_equipment set status = 'operational', inspection_overdue = true where status = 'inspection_overdue'");
            }
            DB::statement("alter table {$table} force row level security");
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        DB::statement('alter table emergency_equipment add column if not exists inspection_overdue boolean not null default false');
        DB::statement("comment on column emergency_equipment.inspection_overdue is '[EQE] Inspección vencida: sin inspección en equipment_check_days (RN-EQE-02); la fija la revisión diaria'");
        $this->swap('emergency_equipment', ['operational', 'observed', 'out_of_service', 'retired'], ['needs_maintenance' => 'observed']);
        $this->swap('client_invitations', ['sent', 'accepted', 'expired', 'revoked'], ['cancelled' => 'revoked', 'declined' => 'revoked']);
        $this->swap('consultant_assignments', ['active', 'ended'], ['revoked' => 'ended']);
    }

    public function down(): void
    {
        $this->swap('emergency_equipment', ['operational', 'needs_maintenance', 'out_of_service', 'retired', 'inspection_overdue'], ['observed' => 'needs_maintenance']);
        DB::statement('alter table emergency_equipment drop column if exists inspection_overdue');
        $this->swap('client_invitations', ['sent', 'accepted', 'declined', 'expired', 'revoked', 'cancelled'], []);
        $this->swap('consultant_assignments', ['active', 'ended', 'revoked'], []);
    }
};
