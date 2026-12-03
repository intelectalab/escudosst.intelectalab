<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-AUL §9: recommendation_rules «draft → active ↔ paused → archived». Hasta ahora solo existía is_active (activa o no).
 * Se agrega status y un disparador los mantiene a la par (is_active = status 'active'), para que el motor de
 * recomendaciones y las pantallas que usan is_active sigan igual:
 *  - si cambia status, is_active lo sigue;
 *  - si solo cambia is_active, activar pasa a 'active' y desactivar a 'paused' (o sigue en 'draft' si nunca se activó).
 * Datos: activas → active; inactivas que ya corrieron alguna vez → paused; el resto → draft; las borradas → archived.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter table recommendation_rules add column if not exists status text not null default 'draft'");
        DB::statement('alter table recommendation_rules drop constraint if exists recommendation_rules_status_check');
        DB::statement("alter table recommendation_rules add constraint recommendation_rules_status_check check (status in ('draft', 'active', 'paused', 'archived'))");
        DB::statement("comment on column recommendation_rules.status is '[AUL] Estado de la regla (M-AUL §9): draft → active ↔ paused → archived; is_active = status active'");
        DB::transaction(function () {
            DB::statement('alter table recommendation_rules no force row level security');
            DB::statement("update recommendation_rules set status = case when deleted_at is not null then 'archived' when is_active then 'active'
                                                                      when last_run_at is not null then 'paused' else 'draft' end,
                                                   is_active = is_active and deleted_at is null");
            DB::statement('alter table recommendation_rules force row level security');
        });
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.trg_recommendation_rules_status() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.status = 'draft' AND NEW.is_active THEN
      NEW.status := 'active';
    END IF;
  ELSIF NEW.status IS DISTINCT FROM OLD.status THEN
    NULL;
  ELSIF NEW.is_active IS DISTINCT FROM OLD.is_active THEN
    NEW.status := CASE WHEN NEW.is_active THEN 'active' WHEN OLD.status = 'draft' THEN 'draft' ELSE 'paused' END;
  END IF;
  NEW.is_active := NEW.status = 'active';
  RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS trg_recommendation_rules_status ON public.recommendation_rules;
CREATE TRIGGER trg_recommendation_rules_status BEFORE INSERT OR UPDATE ON public.recommendation_rules
  FOR EACH ROW EXECUTE FUNCTION public.trg_recommendation_rules_status();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_recommendation_rules_status ON public.recommendation_rules; DROP FUNCTION IF EXISTS public.trg_recommendation_rules_status();');
        DB::statement('alter table recommendation_rules drop column if exists status');
    }
};
