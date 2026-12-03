<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M-MAP RN-MAP-07: biblioteca controlada de pictogramas (NTP 399.010-1), global, la mantiene el administrador de la plataforma:
 * código NTP, nombre, tipo de marcador, imagen subida y activo. Se crea vacía: no se precargan códigos ni imágenes.
 * Mientras un tipo de marcador no tenga pictogramas activos con imagen, el editor sigue con los pictogramas del sistema,
 * rotulados como provisionales; con biblioteca, el marcador de ese tipo elige solo de ella (risk_map_markers.pictogram_code).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
create table if not exists map_pictograms (
    id uuid not null default uuidv7(),
    ntp_code text not null,
    name text not null,
    marker_type text not null check (marker_type in ('hazard', 'mandatory', 'prohibition', 'warning', 'evacuation', 'emergency_equipment', 'first_aid', 'assembly_point', 'fire')),
    image_data bytea,
    image_mime text check (image_mime in ('image/png', 'image/jpeg', 'image/webp')),
    is_active boolean not null default true,
    created_at timestamptz not null default now(),
    created_by uuid references users (id),
    updated_at timestamptz not null default now(),
    updated_by uuid references users (id),
    deleted_at timestamptz,
    primary key (id)
)
SQL);
        DB::statement('create unique index if not exists uq_map_pictograms_ntp_code on map_pictograms (upper(ntp_code)) where deleted_at is null');
        DB::statement("comment on table map_pictograms is '[MAP] Biblioteca controlada de pictogramas NTP 399.010-1 (RN-MAP-07); global, la mantiene el administrador de la plataforma'");
        DB::statement('drop trigger if exists trg_map_pictograms_updated_at on map_pictograms');
        DB::statement('create trigger trg_map_pictograms_updated_at before update on map_pictograms for each row execute function trg_set_updated_at()');
        DB::statement('grant select on map_pictograms to escudo_app');
        DB::statement('grant select, insert, update on map_pictograms to escudo_platform');
    }

    public function down(): void
    {
        DB::statement('drop table if exists map_pictograms');
    }
};
