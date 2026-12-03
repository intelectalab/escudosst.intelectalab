<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-EQE RN-EQE-08: «cada sede debe tener el número mínimo de extintores por tipo de riesgo configurado». La ficha no da los
 * tipos de riesgo ni los mínimos: la empresa los configura (extinguisher_minimums, sin valores precargados) y asigna a cada
 * sede su tipo de riesgo (sites.extinguisher_minimum_id). La brecha va al autodiagnóstico y al expediente SUNAFIL.
 * Permisos: los mismos que cada rol tiene sobre los equipos de emergencia.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
create table if not exists extinguisher_minimums (
    id uuid not null default uuidv7(),
    company_id uuid not null references companies (id),
    risk_type text not null,
    min_extinguishers integer not null check (min_extinguishers > 0),
    notes text,
    created_at timestamptz not null default now(),
    created_by uuid references users (id),
    updated_at timestamptz not null default now(),
    updated_by uuid references users (id),
    deleted_at timestamptz,
    primary key (id),
    constraint uq_extinguisher_minimums_company_id_id unique (company_id, id)
)
SQL);
        DB::statement("comment on table extinguisher_minimums is '[EQE] Mínimo de extintores por tipo de riesgo que configura la empresa (RN-EQE-08)'");
        DB::statement('create unique index if not exists uq_extinguisher_minimums_risk_type on extinguisher_minimums (company_id, lower(risk_type)) where deleted_at is null');
        DB::statement('alter table extinguisher_minimums enable row level security');
        DB::statement('alter table extinguisher_minimums force row level security');
        $co = "NULLIF(current_setting('app.company_id', true), '')::uuid";
        DB::statement('drop policy if exists rls_extinguisher_minimums_company on extinguisher_minimums');
        DB::statement("create policy rls_extinguisher_minimums_company on extinguisher_minimums using (company_id = {$co}) with check (company_id = {$co})");
        foreach (['escudo_app', 'escudo_definer'] as $role) {
            if (DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [$role])) {
                DB::statement("grant select, insert, update on extinguisher_minimums to {$role}");
            }
        }
        DB::statement('drop trigger if exists trg_extinguisher_minimums_updated_at on extinguisher_minimums');
        DB::statement('create trigger trg_extinguisher_minimums_updated_at before update on extinguisher_minimums for each row execute function trg_set_updated_at()');

        DB::statement('alter table sites add column if not exists extinguisher_minimum_id uuid');
        DB::statement('alter table sites drop constraint if exists fk_sites_extinguisher_minimum_id');
        DB::statement('alter table sites add constraint fk_sites_extinguisher_minimum_id foreign key (company_id, extinguisher_minimum_id) references extinguisher_minimums (company_id, id)');
        DB::statement("comment on column sites.extinguisher_minimum_id is '[EQE] RN-EQE-08: tipo de riesgo de la sede (fija su mínimo de extintores)'");

        foreach (['read' => 'Ver', 'create' => 'Crear', 'update' => 'Editar', 'delete' => 'Eliminar (lógico)'] as $action => $verb) {
            DB::connection('platform')->insert(
                "insert into permissions (code, module_code, resource, action, is_sensitive, is_special, description)
                 values (?, 'EQE', 'extinguisher_minimums', ?, false, false, ?) on conflict (code) do nothing",
                ["eqe.extinguisher_minimums.{$action}", $action, "{$verb} · extinguisher_minimums (Equipos de emergencia y botiquines)"]);
            DB::connection('platform')->insert(
                'insert into role_permissions (account_id, role_id, permission_id)
                 select rp.account_id, rp.role_id, n.id from role_permissions rp join permissions p on p.id = rp.permission_id and p.code = ?
                  cross join permissions n where n.code = ? on conflict do nothing',
                ["eqe.emergency_equipment.{$action}", "eqe.extinguisher_minimums.{$action}"]);
        }
    }

    public function down(): void
    {
        DB::statement('alter table sites drop column if exists extinguisher_minimum_id');
        DB::statement('drop table if exists extinguisher_minimums');
    }
};
