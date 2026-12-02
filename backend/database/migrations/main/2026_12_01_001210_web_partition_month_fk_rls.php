<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corrige la limpieza nocturna (RetentionPurge): al pasar las filas de un mes de la partición por defecto a su partición
 * propia, el ATTACH PARTITION revisa las claves foráneas (chatbot_messages → chatbot_conversations). Esa revisión corre
 * con el dueño de la tabla y, como las tablas referidas tienen RLS forzado, no veía las conversaciones y fallaba con
 * «is not present in table chatbot_conversations» aunque existían (servidor, 01/12/2026). Ahora, solo durante el ATTACH
 * y dentro de la misma transacción, se quita el FORCE de las tablas referidas y se vuelve a poner.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.web_partition_month(p_table text, p_month date)
             RETURNS text
             LANGUAGE plpgsql
            AS $function$
            DECLARE
              s date := date_trunc('month', p_month)::date;
              e date := (date_trunc('month', p_month) + interval '1 month')::date;
              n text := format('%s_%s', p_table, to_char(s, 'YYYYMM'));
              d text := p_table || '_default';
              refs text[];
              r text;
            BEGIN
              IF p_table NOT IN ('site_events', 'chatbot_messages') THEN
                RAISE EXCEPTION 'tabla inválida' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF to_regclass(n) IS NOT NULL THEN
                RETURN n;
              END IF;
              EXECUTE format('CREATE TABLE %I (LIKE %I INCLUDING DEFAULTS INCLUDING CONSTRAINTS)', n, p_table);
              -- Las filas del mes que estaban en la partición por defecto pasan a la nueva (la regla de inalterable es de la tabla padre).
              -- El dueño de la tabla solo salta RLS sin FORCE: se quita un momento en la partición por defecto y se vuelve a poner.
              EXECUTE format('ALTER TABLE %I NO FORCE ROW LEVEL SECURITY', d);
              EXECUTE format('WITH m AS (DELETE FROM %I WHERE occurred_at >= %L AND occurred_at < %L RETURNING *) INSERT INTO %I SELECT * FROM m', d, s, e, n);
              EXECUTE format('ALTER TABLE %I FORCE ROW LEVEL SECURITY', d);
              -- El ATTACH revisa las claves foráneas con el dueño: las tablas referidas con RLS forzado se abren solo para esa revisión.
              SELECT coalesce(array_agg(DISTINCT c.confrelid::regclass::text), '{}') INTO refs
                FROM pg_constraint c JOIN pg_class t ON t.oid = c.confrelid
               WHERE c.conrelid = p_table::regclass AND c.contype = 'f' AND t.relforcerowsecurity;
              FOREACH r IN ARRAY refs LOOP
                EXECUTE format('ALTER TABLE %s NO FORCE ROW LEVEL SECURITY', r);
              END LOOP;
              EXECUTE format('ALTER TABLE %I ATTACH PARTITION %I FOR VALUES FROM (%L) TO (%L)', p_table, n, s, e);
              FOREACH r IN ARRAY refs LOOP
                EXECUTE format('ALTER TABLE %s FORCE ROW LEVEL SECURITY', r);
              END LOOP;
              EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', n);
              EXECUTE format('ALTER TABLE %I FORCE ROW LEVEL SECURITY', n);
              RETURN n;
            END $function$
        SQL);
    }

    public function down(): void
    {
        // Sin vuelta atrás: la versión anterior fallaba con claves foráneas hacia tablas con RLS forzado.
    }
};
