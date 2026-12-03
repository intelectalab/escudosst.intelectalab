<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en las fichas (§9):
 *  - M-FOT: credentials «issued → enabled ↔ not_enabled; enabled → expiring → not_enabled; cualquiera → revoked».
 *    active pasa a enabled (o a expiring si vence dentro de credential_expiry_notice_days), blocked y expired pasan a
 *    not_enabled y draft (no se usaba: al emitir se evalúa en el momento) pasa a issued. «Habilitado con observación»
 *    (RN-FOT-13) sigue siendo enabled con observations.
 *  - M-EMO: medical_exam_orders «created → scheduled → attended → result_registered → closed; scheduled → no_show →
 *    scheduled; created → cancelled». La orden programada sin fecha (la que deja la revisión diaria o el cese) pasa a
 *    created; results_received pasa a result_registered y fitness_issued a closed.
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, string $default, array $values, array $renames, array $extra = []): void
    {
        DB::transaction(function () use ($table, $default, $values, $renames, $extra) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
            DB::statement("alter table {$table} no force row level security");
            foreach ($extra as $sql) {
                DB::statement($sql);
            }
            foreach ($renames as $from => $to) {
                DB::statement("update {$table} set status = ? where status = ?", [$to, $from]);
            }
            DB::statement("alter table {$table} force row level security");
            DB::statement("alter table {$table} alter column status set default '{$default}'");
            DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        // Aviso «por vencer» (M-FOT §10): el parámetro de la empresa si existe; si no, 15 días como en la revisión diaria.
        $this->swap('credentials', 'issued', ['issued', 'enabled', 'expiring', 'not_enabled', 'revoked'],
            ['draft' => 'issued', 'blocked' => 'not_enabled', 'expired' => 'not_enabled'],
            ["update credentials set status = 'not_enabled' where status = 'active' and expires_on < (now() at time zone 'America/Lima')::date",
                "update credentials set status = 'expiring' where status = 'active' and expires_on <= (now() at time zone 'America/Lima')::date + 15",
                "update credentials set status = 'enabled' where status = 'active'"]);
        $this->swap('medical_exam_orders', 'created', ['created', 'scheduled', 'attended', 'no_show', 'result_registered', 'closed', 'cancelled'],
            ['results_received' => 'result_registered', 'fitness_issued' => 'closed'],
            ["update medical_exam_orders set status = 'created' where status = 'scheduled' and scheduled_at is null"]);
    }

    public function down(): void
    {
        $this->swap('credentials', 'draft', ['draft', 'issued', 'active', 'blocked', 'expired', 'revoked'],
            ['enabled' => 'active', 'expiring' => 'active', 'not_enabled' => 'blocked']);
        $this->swap('medical_exam_orders', 'scheduled', ['scheduled', 'attended', 'no_show', 'results_received', 'fitness_issued', 'cancelled'],
            ['created' => 'scheduled', 'result_registered' => 'results_received', 'closed' => 'fitness_issued']);
    }
};
