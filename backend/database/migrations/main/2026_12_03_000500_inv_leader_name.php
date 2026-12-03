<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-INV SCR-INV-01: la lista de investigaciones muestra al líder. Se guarda el nombre del integrante con rol «líder» del equipo
 * investigador (lo mantiene el sistema al cambiar el equipo) para listarlo y filtrarlo sin consultas por fila.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE investigations ADD COLUMN IF NOT EXISTS leader_name text');
        DB::statement("COMMENT ON COLUMN investigations.leader_name IS '[INV] SCR-INV-01: nombre del líder del equipo investigador (lo fija el sistema)'");
        DB::statement("UPDATE investigations i SET leader_name = x.name FROM (
                         SELECT DISTINCT ON (t.investigation_id) t.investigation_id, coalesce(w.full_name, u.full_name, t.external_name) AS name
                           FROM investigation_team t LEFT JOIN workers w ON w.id = t.worker_id LEFT JOIN users u ON u.id = t.user_id
                          WHERE t.role = 'leader' AND t.deleted_at IS NULL ORDER BY t.investigation_id, t.created_at) x
                       WHERE x.investigation_id = i.id AND i.leader_name IS NULL");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE investigations DROP COLUMN IF EXISTS leader_name');
    }
};
