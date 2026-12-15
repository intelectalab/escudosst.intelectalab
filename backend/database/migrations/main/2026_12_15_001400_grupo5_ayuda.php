<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 5 · SCR-WEB-45 y §11 de M-WEB: búsquedas del centro de ayuda que no encontraron artículos.
 * Se guarda la búsqueda normalizada (minúsculas, sin espacios repetidos, hasta 100 caracteres), cuántas veces se buscó y
 * cuándo fue la primera y la última vez. Sin IP ni usuario. La escribe y la lee solo la conexión de la plataforma.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists help_search_misses (
              id uuid primary key default uuidv7(),
              query text not null,
              misses integer not null default 1 check (misses > 0),
              first_at timestamptz not null default now(),
              last_at timestamptz not null default now(),
              resolved_at timestamptz,
              constraint ck_help_search_misses_query check (length(query) between 2 and 100),
              constraint uq_help_search_misses_query unique (query)
            )
        SQL);
        DB::statement('alter table help_search_misses enable row level security');
        DB::statement('alter table help_search_misses force row level security');
        DB::statement('drop policy if exists rls_help_search_misses_platform on help_search_misses');
        DB::statement('create policy rls_help_search_misses_platform on help_search_misses to escudo_platform using (true) with check (true)');
        DB::statement('grant select, insert, update on help_search_misses to escudo_platform');
    }

    public function down(): void
    {
        DB::statement('drop table if exists help_search_misses');
    }
};
