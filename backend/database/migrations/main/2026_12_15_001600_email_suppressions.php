<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Avisos del proveedor de correo (Elastic Email y sus marcas): rebote permanente, queja por spam o baja. Se guarda un
 * registro por correo (en minúsculas) con el motivo, la categoría que da el proveedor, cuántas veces llegó el aviso y
 * cuándo. Mientras esté activo, el boletín no le envía. El Dueño lo puede quitar desde Proveedores y claves cuando la
 * persona corrigió su correo. La escribe y la lee solo la conexión de la plataforma.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists email_suppressions (
              id uuid primary key default uuidv7(),
              email text not null,
              reason text not null check (reason in ('bounce', 'complaint', 'unsubscribe')),
              category text,
              provider_message_id text,
              events integer not null default 1 check (events > 0),
              first_at timestamptz not null default now(),
              last_at timestamptz not null default now(),
              cleared_at timestamptz,
              cleared_by uuid references users (id),
              constraint ck_email_suppressions_email check (email = lower(email) and length(email) between 3 and 254),
              constraint uq_email_suppressions_email unique (email)
            )
        SQL);
        DB::statement('alter table email_suppressions owner to escudo_owner');
        DB::statement('alter table email_suppressions enable row level security');
        DB::statement('alter table email_suppressions force row level security');
        DB::statement('drop policy if exists rls_email_suppressions_platform on email_suppressions');
        DB::statement('create policy rls_email_suppressions_platform on email_suppressions to escudo_platform using (true) with check (true)');
        DB::statement('grant select, insert, update on email_suppressions to escudo_platform');
        DB::statement("comment on table email_suppressions is '[SUS] Correos con rebote permanente, queja o baja avisados por el proveedor de correo'");
    }

    public function down(): void
    {
        DB::statement('drop table if exists email_suppressions');
    }
};
