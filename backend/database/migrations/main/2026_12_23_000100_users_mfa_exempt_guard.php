<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de seguridad (22/12): users.mfa_exempt (cuenta de prueba sin verificación en dos pasos) solo se marca desde la
 * consola del servidor (escudo:cuenta-prueba, conexión de la plataforma). La base lo hace cumplir: la conexión de la
 * aplicación (escudo_app) no puede ponerlo en true al crear un usuario ni cambiarlo después, aunque algún endpoint
 * enviara el campo por asignación masiva.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::unprepared(self::SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists trg_users_mfa_exempt_guard on users;
            drop function if exists trg_users_mfa_exempt_guard();
            SQL);
    }

    public const SQL = <<<'SQL'
        create or replace function trg_users_mfa_exempt_guard() returns trigger
        language plpgsql as $$
        begin
          if (tg_op = 'INSERT' and new.mfa_exempt)
             or (tg_op = 'UPDATE' and new.mfa_exempt is distinct from old.mfa_exempt) then
            if pg_has_role(current_user, 'escudo_app', 'MEMBER')
               and not coalesce((select rolsuper from pg_roles where rolname = current_user), false) then
              raise exception 'users.mfa_exempt solo se cambia desde la consola del servidor (escudo:cuenta-prueba)'
                using errcode = 'insufficient_privilege';
            end if;
          end if;
          return new;
        end $$;
        drop trigger if exists trg_users_mfa_exempt_guard on users;
        create trigger trg_users_mfa_exempt_guard before insert or update of mfa_exempt on users
          for each row execute function trg_users_mfa_exempt_guard();
        SQL;
};
