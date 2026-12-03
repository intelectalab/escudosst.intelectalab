<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en las fichas (§9):
 *  - M-CH5: safety_talks «draft → closed; draft → cancelled». scheduled pasa a draft (registrada, sin firmas) y held a closed
 *    (realizada: la primera firma de un asistente la cierra, RN-CH5-01). El valor por defecto pasa a draft.
 *  - M-AUI: audits «planned → in_progress → report_pending → closed; planned → cancelled». report_draft y completed pasan a
 *    report_pending (trabajo de campo terminado, con conclusiones; falta cerrar con el informe y los hallazgos atendidos).
 *  - M-INV: investigations «open → in_analysis → report_draft → approved → closed; open → overdue». analysis pasa a
 *    in_analysis, committee_review a report_draft (informe armado, en revisión) y actions_in_progress a approved (aprobada con
 *    sus acciones en curso; se cierra sola cuando todas se verifican).
 *  - M-SIM: drills «planned → executed → evaluated → closed; planned → cancelled». Se agrega closed. Los simulacros ya
 *    evaluados con su informe adjunto quedan cerrados (antes «evaluado» ya era el paso final e inmutable).
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, array $values, array $renames, ?string $default = null, ?string $extra = null): void
    {
        DB::transaction(function () use ($table, $values, $renames, $default, $extra) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($renames as $from => $to) {
                DB::statement("update {$table} set status = ? where status = ?", [$to, $from]);
            }
            if ($extra) {
                DB::statement($extra);
            }
            DB::statement("alter table {$table} force row level security");
            if ($default) {
                DB::statement("alter table {$table} alter column status set default '{$default}'");
            }
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        $this->swap('safety_talks', ['draft', 'closed', 'cancelled'], ['scheduled' => 'draft', 'held' => 'closed'], 'draft');
        $this->swap('audits', ['planned', 'in_progress', 'report_pending', 'closed', 'cancelled'], ['report_draft' => 'report_pending', 'completed' => 'report_pending']);
        $this->swap('investigations', ['open', 'in_analysis', 'report_draft', 'approved', 'closed', 'overdue'],
            ['analysis' => 'in_analysis', 'committee_review' => 'report_draft', 'actions_in_progress' => 'approved']);
        $this->swap('drills', ['planned', 'executed', 'evaluated', 'closed', 'cancelled'], [], null,
            "update drills set status = 'closed' where status = 'evaluated' and report_file_id is not null");
    }

    public function down(): void
    {
        $this->swap('safety_talks', ['scheduled', 'held', 'cancelled'], ['draft' => 'scheduled', 'closed' => 'held'], 'held');
        $this->swap('audits', ['planned', 'in_progress', 'report_draft', 'completed', 'closed', 'cancelled'], ['report_pending' => 'completed']);
        $this->swap('investigations', ['open', 'analysis', 'committee_review', 'approved', 'actions_in_progress', 'closed', 'overdue'],
            ['in_analysis' => 'analysis', 'report_draft' => 'committee_review']);
        $this->swap('drills', ['planned', 'executed', 'evaluated', 'cancelled'], ['closed' => 'evaluated']);
    }
};
