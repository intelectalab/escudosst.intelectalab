<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en las fichas (§9):
 *  - M-RIS: risst_versions «draft → submitted → approved → effective → obsolete» (in_review pasa a submitted, current a effective).
 *    risst_deliveries «pending → delivered; delivered → voided»: «entregado» es la entrega con la firma del trabajador o el cargo
 *    firmado (RN-RIS-05), lo que antes era signed. Lo que antes era delivered (entregado sin firma ni cargo) sigue pendiente de
 *    firma: pasa a pending conservando su medio y fecha. El indicador «% RISST entregado» cuenta lo mismo que antes.
 *  - M-MAP: risk_maps «draft → in_review → approved → effective → superseded; effective ↔ review_required»
 *    (current pasa a effective, obsolete a superseded).
 *  - M-MAG: monitoring_campaigns «planned → in_progress → results_loaded → closed» (completed pasa a results_loaded;
 *    report_received —informe recibido, paso opcional— es la misma etapa con el informe adjunto: pasa a results_loaded).
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @param array<int, array{0: string, 1: array<int, mixed>}> $updates */
    private function swap(string $table, array $values, array $updates): void
    {
        DB::transaction(function () use ($table, $values, $updates) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($updates as [$sql, $bind]) {
                DB::statement("update {$table} set {$sql}", $bind);
            }
            DB::statement("alter table {$table} force row level security");
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    private static function rename(string $from, string $to): array
    {
        return ['status = ? where status = ?', [$to, $from]];
    }

    private function currentIndex(string $status): void
    {
        DB::statement('drop index if exists uq_risst_versions_2');
        DB::statement("create unique index if not exists uq_risst_versions_2 on risst_versions (company_id, status) where (status = '{$status}') and deleted_at is null");
    }

    public function up(): void
    {
        DB::statement('drop index if exists uq_risst_versions_2');
        $this->swap('risst_versions', ['draft', 'submitted', 'approved', 'effective', 'obsolete'],
            [self::rename('in_review', 'submitted'), self::rename('current', 'effective')]);
        $this->currentIndex('effective');
        $this->swap('risst_deliveries', ['pending', 'delivered', 'voided'], [
            ["status = 'pending' where status = 'delivered' and signature_id is null and acknowledgement_file_id is null", []],
            self::rename('signed', 'delivered'),
        ]);
        $this->swap('risk_maps', ['draft', 'in_review', 'approved', 'effective', 'review_required', 'superseded'],
            [self::rename('current', 'effective'), self::rename('obsolete', 'superseded')]);
        $this->swap('monitoring_campaigns', ['planned', 'in_progress', 'results_loaded', 'closed'],
            [self::rename('completed', 'results_loaded'), self::rename('report_received', 'results_loaded')]);
    }

    public function down(): void
    {
        DB::statement('drop index if exists uq_risst_versions_2');
        $this->swap('risst_versions', ['draft', 'in_review', 'approved', 'current', 'obsolete'],
            [self::rename('submitted', 'in_review'), self::rename('effective', 'current')]);
        $this->currentIndex('current');
        $this->swap('risst_deliveries', ['pending', 'delivered', 'signed', 'voided'], [
            self::rename('delivered', 'signed'),
            ["status = 'delivered' where status = 'pending' and delivered_on is not null", []],
        ]);
        $this->swap('risk_maps', ['draft', 'in_review', 'approved', 'current', 'review_required', 'obsolete'],
            [self::rename('effective', 'current'), self::rename('superseded', 'obsolete')]);
        $this->swap('monitoring_campaigns', ['planned', 'in_progress', 'completed', 'report_received', 'closed'],
            [self::rename('results_loaded', 'completed')]);
    }
};
