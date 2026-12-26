<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores por población (RN-DSH-09): cada valor guardado dice de quién es (toda la fuerza laboral, personal propio o contratistas)
 * y, si es de contratistas, puede nombrar uno. Además, cada meta de un objetivo guarda de qué valor salió (RN-POL-07 del kit v1.10).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table kpi_snapshots add column if not exists population text not null default 'all';
            alter table kpi_snapshots add column if not exists contractor_id uuid;
            alter table kpi_snapshots drop constraint if exists kpi_snapshots_population_check;
            alter table kpi_snapshots add constraint kpi_snapshots_population_check check (population in ('all', 'own', 'contractor'));
            alter table kpi_snapshots drop constraint if exists ck_kpi_snapshots_contractor;
            alter table kpi_snapshots add constraint ck_kpi_snapshots_contractor check (contractor_id is null or population = 'contractor');
            alter table kpi_snapshots drop constraint if exists fk_kpi_snapshots_contractor_id;
            alter table kpi_snapshots add constraint fk_kpi_snapshots_contractor_id foreign key (company_id, contractor_id) references contractors(company_id, id);
            create index if not exists idx_kpi_snapshots_fk_contractor_id on kpi_snapshots (company_id, contractor_id);
            drop index if exists uq_kpi_snapshots_1;
            create unique index uq_kpi_snapshots_1 on kpi_snapshots (company_id, kpi_definition_id, period_start, period_end, site_id, area_id, population, contractor_id) nulls not distinct;
            alter table objective_targets add column if not exists kpi_snapshot_id uuid;
            alter table objective_targets drop constraint if exists fk_objective_targets_kpi_snapshot_id;
            alter table objective_targets add constraint fk_objective_targets_kpi_snapshot_id foreign key (company_id, kpi_snapshot_id) references kpi_snapshots(company_id, id);
            create index if not exists idx_objective_targets_fk_kpi_snapshot_id on objective_targets (company_id, kpi_snapshot_id);
            comment on column kpi_snapshots.population is 'De quién es el valor: all (toda la fuerza laboral), own (personal propio) o contractor (contratistas)';
            comment on column objective_targets.kpi_snapshot_id is 'Valor guardado del indicador del que salió actual_value';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            alter table objective_targets drop column if exists kpi_snapshot_id;
            delete from kpi_snapshots where population <> 'all';
            drop index if exists uq_kpi_snapshots_1;
            alter table kpi_snapshots drop column if exists contractor_id;
            alter table kpi_snapshots drop column if exists population;
            create unique index uq_kpi_snapshots_1 on kpi_snapshots (company_id, kpi_definition_id, period_start, period_end, site_id, area_id) nulls not distinct;
            SQL);
    }
};
