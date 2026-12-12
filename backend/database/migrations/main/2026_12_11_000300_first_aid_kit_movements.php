<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EQE-03 (SCR-EQE-03 «Contenido … reposición»): consumos y reposiciones de cada ítem del botiquín con su historial. El movimiento
 * cambia la cantidad actual del ítem (y con ello el estado del botiquín, RN-EQE-04). Usa los permisos del contenido del botiquín.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
create table if not exists first_aid_kit_movements (
    id uuid not null default uuidv7(),
    company_id uuid not null references companies (id),
    kit_id uuid not null,
    item_id uuid not null,
    movement_type text not null check (movement_type in ('consumption', 'replenishment')),
    quantity numeric(12,2) not null check (quantity > 0),
    quantity_after numeric(12,2) not null check (quantity_after >= 0),
    reason text,
    expires_on date,
    lot text,
    moved_at timestamptz not null default now(),
    created_at timestamptz not null default now(),
    created_by uuid references users (id),
    primary key (id),
    constraint fk_first_aid_kit_movements_kit foreign key (company_id, kit_id) references first_aid_kits (company_id, id),
    constraint fk_first_aid_kit_movements_item foreign key (company_id, item_id) references first_aid_kit_items (company_id, id)
)
SQL);
        DB::statement("comment on table first_aid_kit_movements is '[EQE] Consumos y reposiciones de los ítems del botiquín (EQE-03)'");
        DB::statement('create index if not exists idx_first_aid_kit_movements_item on first_aid_kit_movements (item_id, moved_at desc)');
        DB::statement('alter table first_aid_kit_movements enable row level security');
        DB::statement('alter table first_aid_kit_movements force row level security');
        $co = "NULLIF(current_setting('app.company_id', true), '')::uuid";
        DB::statement('drop policy if exists rls_first_aid_kit_movements_company on first_aid_kit_movements');
        DB::statement("create policy rls_first_aid_kit_movements_company on first_aid_kit_movements using (company_id = {$co}) with check (company_id = {$co})");
        foreach (['escudo_app', 'escudo_definer'] as $role) {
            if (DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [$role])) {
                DB::statement("grant select, insert on first_aid_kit_movements to {$role}");
            }
        }
    }

    public function down(): void
    {
        DB::statement('drop table if exists first_aid_kit_movements');
    }
};
