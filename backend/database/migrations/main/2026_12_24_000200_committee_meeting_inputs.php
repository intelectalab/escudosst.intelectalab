<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Inicio del Comité: «Avisar que no puedo ir» y «Proponer un tema» para una reunión programada (M-COM SCR-COM-07).
 * La agenda y la asistencia oficiales siguen en committee_meetings: aquí solo queda lo que cada integrante avisa o propone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create table if not exists committee_meeting_inputs (
              id uuid primary key default uuidv7(),
              company_id uuid not null references companies (id),
              meeting_id uuid not null,
              kind text not null check (kind in ('absence', 'topic')),
              body text,
              user_id uuid not null references users (id),
              created_at timestamptz not null default now(),
              deleted_at timestamptz,
              constraint fk_committee_meeting_inputs_meeting foreign key (company_id, meeting_id) references committee_meetings (company_id, id),
              constraint ck_committee_meeting_inputs_topic check (kind <> 'topic' or length(btrim(body)) between 3 and 200)
            );
            create unique index if not exists uq_committee_meeting_inputs_absence on committee_meeting_inputs (company_id, meeting_id, user_id) where kind = 'absence' and deleted_at is null;
            create index if not exists idx_committee_meeting_inputs_meeting on committee_meeting_inputs (company_id, meeting_id) where deleted_at is null;
            alter table committee_meeting_inputs owner to escudo_owner;
            alter table committee_meeting_inputs enable row level security;
            alter table committee_meeting_inputs force row level security;
            drop policy if exists rls_committee_meeting_inputs_company on committee_meeting_inputs;
            create policy rls_committee_meeting_inputs_company on committee_meeting_inputs to escudo_app
              using (company_id = nullif(current_setting('app.company_id', true), '')::uuid)
              with check (company_id = nullif(current_setting('app.company_id', true), '')::uuid);
            grant select, insert, update on committee_meeting_inputs to escudo_app;
            comment on table committee_meeting_inputs is '[COM] Aviso de ausencia o tema propuesto por un integrante para una reunión programada';
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists committee_meeting_inputs');
    }
};
