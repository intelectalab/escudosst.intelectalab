<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 2 (operación en campo):
 * - M-EPP SCR-EPP-02: el requerimiento de EPP del puesto guarda el control del IPERC que lo origina.
 * - M-PTR §9, RN-PTR-01/03: estados «checks_passed» y «blocked» (con motivo), requisitos y rangos de gases propios del tipo de permiso.
 * - M-SIM RN-SIM-04: parámetro de brigadas obligatorias por sede (vacío hasta definirlo).
 * - M-EQE RN-EQE-01: agente del extintor y periodicidad de recarga y prueba hidrostática por agente
 *   (parámetros «clave.agente» con el mismo valor general, marcados a confirmar con la NTP).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    private const AGENTS = ['pqs' => 'PQS', 'co2' => 'CO2', 'water' => 'agua', 'k' => 'clase K'];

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
        DB::statement('alter table work_permits add column if not exists blocked_reason text');
        DB::statement('alter table work_permits add column if not exists checks_passed_at timestamptz');
        DB::statement('alter table work_permits drop constraint if exists work_permits_status_check');
        DB::statement("alter table work_permits add constraint work_permits_status_check check (status = any (array['draft', 'checks_passed', 'blocked', 'pending_approval',
                       'approved', 'rejected', 'active', 'suspended', 'closed', 'expired']))");
        DB::statement("alter table permit_types add column if not exists required_training_ids uuid[] not null default '{}'");
        DB::statement("alter table permit_types add column if not exists required_ppe_item_ids uuid[] not null default '{}'");
        DB::statement('alter table permit_types add column if not exists requires_fitness boolean not null default true');
        DB::statement('alter table permit_types add column if not exists requires_sctr boolean not null default true');
        DB::statement('alter table permit_types add column if not exists gas_ranges jsonb');

        DB::statement('alter table ppe_position_requirements add column if not exists iperc_control_id uuid references iperc_controls(id)');
        $this->eachCompany("update ppe_position_requirements r set iperc_control_id = x.id from (
                         select distinct on (coalesce(ir.position_id, m.position_id), c.ppe_item_id) c.id, coalesce(ir.position_id, m.position_id) as position_id, c.ppe_item_id, c.company_id
                           from iperc_controls c join iperc_rows ir on ir.id = c.iperc_row_id join iperc_versions v on v.id = ir.iperc_version_id
                           join iperc_matrices m on m.id = v.iperc_matrix_id
                          where c.deleted_at is null and ir.deleted_at is null and c.ppe_item_id is not null and v.status in ('approved', 'current')
                          order by coalesce(ir.position_id, m.position_id), c.ppe_item_id, v.version_number desc, ir.row_number) x
                        where r.iperc_control_id is null and r.conditions = 'Del IPERC aprobado' and r.position_id = x.position_id and r.ppe_item_id = x.ppe_item_id
                          and r.company_id = x.company_id");

        DB::statement('alter table emergency_equipment add column if not exists extinguisher_agent text');
        DB::statement('alter table emergency_equipment drop constraint if exists emergency_equipment_extinguisher_agent_check');
        DB::statement("alter table emergency_equipment add constraint emergency_equipment_extinguisher_agent_check
                       check (extinguisher_agent is null or extinguisher_agent = any (array['pqs', 'co2', 'water', 'k', 'other']))");
        // M-SIM RN-SIM-04: brigadas obligatorias por sede; la ficha no dice cuáles: queda vacío y «a confirmar».
        $platform = DB::connection('platform');   // los parámetros globales los escribe la plataforma (RLS)
        $platform->insert("insert into legal_parameters (company_id, key, value, value_type, description, valid_from, to_confirm)
                    select null, 'sim_required_brigade_types', '[]', 'json',
                           'Tipos de brigada obligatorios en cada sede (evacuation, first_aid, firefighting, rescue, communications, general). Vacío: no se controla.',
                           '2000-01-01', true
                     where not exists (select 1 from legal_parameters where key = 'sim_required_brigade_types' and company_id is null and deleted_at is null)");
        foreach (['extinguisher_recharge_months' => 'Meses entre recargas del extintor de ', 'hydrostatic_test_years' => 'Años entre pruebas hidrostáticas del extintor de '] as $key => $desc) {
            $g = $platform->selectOne('select value, value_type, valid_from from legal_parameters where key = ? and company_id is null and deleted_at is null order by valid_from desc limit 1', [$key]);
            if (! $g) {
                continue;
            }
            foreach (self::AGENTS as $agent => $name) {
                $platform->insert('insert into legal_parameters (company_id, key, value, value_type, description, valid_from, to_confirm)
                            select null, ?, ?, ?, ?, ?, true where not exists (select 1 from legal_parameters where key = ? and company_id is null and deleted_at is null)',
                    ["{$key}.{$agent}", $g->value, $g->value_type, $desc.$name.' (igual al general hasta confirmar con la NTP).', $g->valid_from, "{$key}.{$agent}"]);
            }
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete("delete from legal_parameters where company_id is null and key = 'sim_required_brigade_types'");
        DB::connection('platform')->delete("delete from legal_parameters where company_id is null and (key like 'extinguisher_recharge_months.%' or key like 'hydrostatic_test_years.%')");
        DB::statement('alter table emergency_equipment drop constraint if exists emergency_equipment_extinguisher_agent_check');
        DB::statement('alter table emergency_equipment drop column if exists extinguisher_agent');
        DB::statement('alter table ppe_position_requirements drop column if exists iperc_control_id');
        $this->eachCompany("update work_permits set status = 'draft' where status in ('checks_passed', 'blocked')");
        DB::statement('alter table work_permits drop constraint if exists work_permits_status_check');
        DB::statement("alter table work_permits add constraint work_permits_status_check check (status = any (array['draft', 'pending_approval', 'approved', 'rejected',
                       'active', 'suspended', 'closed', 'expired']))");
        foreach (['blocked_reason', 'checks_passed_at'] as $c) {
            DB::statement("alter table work_permits drop column if exists {$c}");
        }
        foreach (['required_training_ids', 'required_ppe_item_ids', 'requires_fitness', 'requires_sctr', 'gas_ranges'] as $c) {
            DB::statement("alter table permit_types drop column if exists {$c}");
        }
    }
};
