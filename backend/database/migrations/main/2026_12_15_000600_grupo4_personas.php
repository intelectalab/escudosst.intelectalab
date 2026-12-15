<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 4 (personas, contratistas y configuración): estados que piden las fichas — contratista invitado y en
 * incorporación (M-CTR §9), descanso en curso y finalizado (M-DES §9), documento con revisión vencida y archivado con motivo
 * (M-DOC §9) y sesión de capacitación cerrada (M-CAP §9).
 */
return new class extends Migration
{
    private function status(string $table, array $values): void
    {
        DB::statement("alter table {$table} drop constraint if exists {$table}_status_check");
        DB::statement("alter table {$table} add constraint {$table}_status_check check (status in ('".implode("', '", $values)."'))");
    }

    public function up(): void
    {
        $this->status('contractors', ['invited', 'onboarding', 'active', 'suspended', 'blocked', 'inactive']);
        DB::statement('alter table contractors add column if not exists invited_at timestamptz');
        $this->status('absences', ['registered', 'validated', 'active', 'finished', 'closed', 'cancelled']);
        $this->status('documents', ['draft', 'active', 'review_overdue', 'obsolete', 'archived']);
        DB::statement('alter table documents add column if not exists archived_reason text, add column if not exists archived_at timestamptz');
        $this->status('training_sessions', ['scheduled', 'held', 'closed', 'cancelled']);
    }

    public function down(): void
    {
        $this->status('training_sessions', ['scheduled', 'held', 'closed', 'cancelled']);
        DB::statement('alter table documents drop column if exists archived_reason, drop column if exists archived_at');
        DB::statement('alter table contractors drop column if exists invited_at');
    }
};
