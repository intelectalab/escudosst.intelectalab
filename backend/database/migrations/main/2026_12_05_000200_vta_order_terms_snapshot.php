<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SCR-VTA-16 / RN-VTA-19: además de la fecha en que el comprador aceptó las condiciones, el pedido guarda una copia del
 * texto que aceptó (la frase de la casilla y la política de reembolso de la oferta en ese momento) y su huella SHA-256.
 * Así, si la empresa cambia después la política, se sabe qué aceptó cada comprador (como la versión firmada del contrato
 * en el CRM).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table orders add column if not exists terms_accepted_text text');
        DB::statement('alter table orders add column if not exists terms_accepted_sha256 bytea');
        DB::statement("comment on column orders.terms_accepted_text is '[VTA] Copia de las condiciones que aceptó el comprador (casilla y política de reembolso de la oferta en ese momento)'");
        DB::statement("comment on column orders.terms_accepted_sha256 is '[VTA] Huella SHA-256 de terms_accepted_text'");
    }

    public function down(): void
    {
        DB::statement('alter table orders drop column if exists terms_accepted_sha256');
        DB::statement('alter table orders drop column if exists terms_accepted_text');
    }
};
