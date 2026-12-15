<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * docs/05 §4.10: «Reembolso de una venta: lo registra el administrador de ventas; si la empresa lo configura, lo confirma otra persona».
 * Con el ajuste refund_second_approval encendido, el reembolso queda como solicitud hasta que otra persona lo confirma o rechaza.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(self::SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists refund_requests');
    }

    public const SQL = <<<'SQL'
        create table if not exists refund_requests (
          id uuid primary key default uuidv7(),
          company_id uuid not null references companies (id),
          order_id uuid not null references orders (id),
          amount numeric(12,2) not null check (amount > 0),
          seats integer check (seats is null or seats > 0),
          reason text not null check (length(reason) between 5 and 300),
          status text not null default 'pending' check (status in ('pending', 'confirmed', 'rejected')),
          requested_by uuid not null references users (id),
          requested_at timestamptz not null default now(),
          decided_by uuid references users (id),
          decided_at timestamptz,
          decision_note text,
          created_at timestamptz not null default now(),
          updated_at timestamptz not null default now(),
          constraint ck_refund_requests_decision check (status = 'pending' or (decided_by is not null and decided_at is not null)),
          constraint ck_refund_requests_other_person check (decided_by is null or decided_by <> requested_by)
        );
        create unique index if not exists uq_refund_requests_pending on refund_requests (order_id) where status = 'pending';
        create index if not exists ix_refund_requests_company on refund_requests (company_id, status);
        alter table refund_requests owner to escudo_owner;
        alter table refund_requests enable row level security;
        alter table refund_requests force row level security;
        drop policy if exists rls_refund_requests_company on refund_requests;
        create policy rls_refund_requests_company on refund_requests to escudo_app
          using (company_id = nullif(current_setting('app.company_id', true), '')::uuid)
          with check (company_id = nullif(current_setting('app.company_id', true), '')::uuid);
        grant select, insert, update on refund_requests to escudo_app;
        comment on table refund_requests is '[VTA] Reembolso registrado que espera la confirmación de otra persona (docs/05 §4.10)';
        SQL;
};
