<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-DSH §8 y RN-DSH-06: el valor guardado de un mes pasa de «provisional» (mes en curso) a «closed» (mes terminado) y un mes
 * cerrado no se recalcula salvo reproceso explícito, que queda en la bitácora (reprocessed_at, reprocess_reason).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(fn () => DB::unprepared(self::SQL));
    }

    public function down(): void
    {
        DB::statement('alter table kpi_snapshots drop column if exists status, drop column if exists closed_at, drop column if exists reprocessed_at, drop column if exists reprocess_reason');
    }

    public const SQL = <<<'SQL'
        alter table kpi_snapshots
          add column if not exists status text not null default 'provisional' check (status in ('provisional', 'closed')),
          add column if not exists closed_at timestamptz,
          add column if not exists reprocessed_at timestamptz,
          add column if not exists reprocess_reason text;
        comment on column kpi_snapshots.status is 'provisional: mes en curso (se actualiza cada día) · closed: mes terminado (no se recalcula salvo reproceso explícito)';
        -- Los meses ya terminados quedan cerrados solo si su valor se calculó al último día del mes; si no, el próximo cálculo los completa y cierra.
        alter table kpi_snapshots no force row level security;
        update kpi_snapshots set status = 'closed', closed_at = now()
         where period_end = (date_trunc('month', period_start) + interval '1 month - 1 day')::date
           and period_end < (now() at time zone 'America/Lima')::date and status = 'provisional';
        alter table kpi_snapshots force row level security;
        SQL;
};
