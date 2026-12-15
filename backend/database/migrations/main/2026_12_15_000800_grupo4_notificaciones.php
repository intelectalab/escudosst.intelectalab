<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 4: el aviso guarda su estado (M-NOT §9): pendiente → enviado → leído; pendiente → anulado.
 * «Enviado» cuando llega su hora (scheduled_for o la creación); «leído» al marcarlo; «anulado» si se descarta o elimina antes de
 * enviarse (el objeto se resolvió). Lo mantiene un disparador para que todos los lugares que crean o leen avisos queden al día.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter table notifications add column if not exists status text not null default 'pending'");
        DB::statement('alter table notifications drop constraint if exists notifications_status_check');
        DB::statement("alter table notifications add constraint notifications_status_check check (status in ('pending', 'sent', 'read', 'cancelled'))");
        DB::unprepared(<<<'SQL'
            create or replace function notifications_status_sync() returns trigger language plpgsql as $$
            begin
                if new.status = 'cancelled' then
                    return new;
                end if;
                if new.read_at is not null then
                    new.status := 'read';
                elsif new.status = 'pending' and (new.dismissed_at is not null or new.deleted_at is not null) then
                    new.status := 'cancelled';
                elsif new.status = 'pending' and coalesce(new.scheduled_for, new.created_at, now()) <= now() then
                    new.status := 'sent';
                end if;
                return new;
            end $$;
            drop trigger if exists trg_notifications_status on notifications;
            create trigger trg_notifications_status before insert or update on notifications for each row execute function notifications_status_sync();
            SQL);
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            DB::connection('pgsql')->transaction(function () use ($c) {
                DB::connection('pgsql')->select("select set_config('app.company_id', ?, true)", [$c->id]);
                DB::connection('pgsql')->update("update notifications set status = case when read_at is not null then 'read'
                                                   when coalesce(scheduled_for, created_at) <= now() then 'sent' else 'pending' end");
            });
        }
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists trg_notifications_status on notifications; drop function if exists notifications_status_sync()');
        DB::statement('alter table notifications drop column if exists status');
    }
};
