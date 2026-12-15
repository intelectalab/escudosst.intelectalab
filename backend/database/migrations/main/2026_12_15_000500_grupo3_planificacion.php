<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 3 (planificación y riesgos): meta con unidad y evidencia (M-POL RN-POL-05, SCR-POL-04), control del
 * IPERC «en implementación» y «rechazado» (M-IPC §9), actividad del PASST con indicador y recursos (SCR-PAS-02), tema del programa
 * de capacitación con base legal (SCR-PCA-02) y respuesta psicosocial sin columna del trabajador (M-PSI RN-PSI-01).
 */
return new class extends Migration
{
    /** Sin transacción envolvente: la estructura la cambia el rol dueño y los datos la conexión de la aplicación (su política RLS), empresa por empresa. */
    public $withinTransaction = false;

    private function eachCompany(string $sql): void
    {
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            $app = DB::connection('pgsql');
            $app->transaction(function () use ($app, $c, $sql) {
                $app->select("select set_config('app.company_id', ?, true)", [$c->id]);
                $app->update($sql);
            });
        }
    }

    public function up(): void
    {
        DB::statement('alter table objective_targets add column if not exists unit text, add column if not exists evidence_file_id uuid references files(id)');
        // La unidad que ya tenía el objetivo pasa a sus metas sin unidad.
        $this->eachCompany("update objective_targets t set unit = o.unit from sst_objectives o where o.id = t.objective_id and t.unit is null and trim(coalesce(o.unit, '')) <> ''");
        DB::statement('alter table iperc_controls drop constraint if exists iperc_controls_status_check');
        DB::statement("alter table iperc_controls add constraint iperc_controls_status_check check (status in ('existing', 'proposed', 'in_progress', 'implemented', 'verified', 'rejected', 'cancelled'))");
        DB::statement('alter table program_activities add column if not exists indicator text, add column if not exists resources text');
        DB::statement('alter table training_program_items add column if not exists legal_basis text');
        // M-PCA RN-PCA-06: versiones del programa de capacitación (una por número dentro del año).
        DB::statement('alter table training_programs add column if not exists version_number int not null default 1, add column if not exists previous_program_id uuid references training_programs(id)');
        DB::statement('drop index if exists uq_training_programs_1');
        DB::statement('create unique index if not exists uq_training_programs_version on training_programs (company_id, year, version_number) where deleted_at is null');
        DB::statement('alter table psychosocial_responses drop column if exists worker_id');
        // M-COM §9: comité en conformación → instalado → activo → vencido; elección con acta certificada.
        DB::statement('alter table committees drop constraint if exists committees_status_check');
        $this->eachCompany("update committees set status = 'expired' where status = 'ended'");
        DB::statement("alter table committees add constraint committees_status_check check (status in ('forming', 'installed', 'active', 'expired'))");
        DB::statement('alter table elections drop constraint if exists elections_status_check');
        DB::statement("alter table elections add constraint elections_status_check check (status in ('convened', 'nominations_open', 'nominations_closed', 'voting_open', 'voting_closed',
                       'results_published', 'certified', 'annulled', 'cancelled'))");
        // M-LBA RN-LBA-08: lista de verificación y versión con la que se ejecutó el diagnóstico.
        DB::statement('alter table baseline_assessments add column if not exists checklist_code text, add column if not exists checklist_version text');
        // M-MRL SCR-MRL-02: último resultado de cada requisito (con su fecha) para la tabla y el Excel de la matriz.
        DB::statement("alter table legal_requirements add column if not exists last_result text check (last_result in ('compliant', 'partial', 'non_compliant', 'not_applicable')),
                       add column if not exists last_evaluated_on date");
        $this->eachCompany('update legal_requirements r set last_result = e.result, last_evaluated_on = e.evaluated_on
                         from (select distinct on (legal_requirement_id) legal_requirement_id, result, evaluated_on from requirement_evaluations
                                where deleted_at is null order by legal_requirement_id, evaluated_on desc, created_at desc) e
                        where e.legal_requirement_id = r.id');
    }

    public function down(): void
    {
        DB::statement('alter table legal_requirements drop column if exists last_result, drop column if exists last_evaluated_on');
        DB::statement('alter table baseline_assessments drop column if exists checklist_code, drop column if exists checklist_version');
        $this->eachCompany("update elections set status = 'results_published' where status = 'certified'");
        DB::statement('alter table elections drop constraint if exists elections_status_check');
        DB::statement("alter table elections add constraint elections_status_check check (status in ('convened', 'nominations_open', 'nominations_closed', 'voting_open', 'voting_closed',
                       'results_published', 'annulled', 'cancelled'))");
        DB::statement('alter table committees drop constraint if exists committees_status_check');
        $this->eachCompany("update committees set status = case status when 'expired' then 'ended' when 'installed' then 'forming' else status end");
        DB::statement("alter table committees add constraint committees_status_check check (status in ('forming', 'active', 'ended'))");
        DB::statement('alter table psychosocial_responses add column if not exists worker_id uuid references workers(id)');
        DB::statement('drop index if exists uq_training_programs_version');
        DB::statement('create unique index if not exists uq_training_programs_1 on training_programs (company_id, year) where deleted_at is null');
        DB::statement('alter table training_programs drop column if exists previous_program_id, drop column if exists version_number');
        DB::statement('alter table training_program_items drop column if exists legal_basis');
        DB::statement('alter table program_activities drop column if exists indicator, drop column if exists resources');
        $this->eachCompany("update iperc_controls set status = 'proposed' where status in ('in_progress', 'rejected')");
        DB::statement('alter table iperc_controls drop constraint if exists iperc_controls_status_check');
        DB::statement("alter table iperc_controls add constraint iperc_controls_status_check check (status in ('existing', 'proposed', 'implemented', 'verified', 'cancelled'))");
        DB::statement('alter table objective_targets drop column if exists unit, drop column if exists evidence_file_id');
    }
};
