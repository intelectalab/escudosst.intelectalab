<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-SUN RN-SUN-05 y §9 («generated → draft, nueva versión»): cada armado del expediente es una versión numerada; sus ítems
 * quedan con la versión y su copia congelada (los de versiones anteriores se conservan archivados).
 * RN-SUN-09: el historial de accesos del inspector registra el documento visto (acción «document» con el ítem).
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE inspection_dossiers ADD COLUMN IF NOT EXISTS version_number integer NOT NULL DEFAULT 0');
        DB::statement("COMMENT ON COLUMN inspection_dossiers.version_number IS '[SUN] RN-SUN-05: versión del expediente (cada armado suma una)'");
        DB::statement('ALTER TABLE dossier_items ADD COLUMN IF NOT EXISTS dossier_version integer');
        DB::statement("COMMENT ON COLUMN dossier_items.dossier_version IS '[SUN] RN-SUN-05: versión del expediente en que se congeló el ítem'");
        DB::statement('UPDATE inspection_dossiers SET version_number = 1 WHERE built_at IS NOT NULL AND version_number = 0');
        DB::statement('UPDATE dossier_items i SET dossier_version = 1 FROM inspection_dossiers d WHERE d.id = i.dossier_id AND i.deleted_at IS NULL AND i.dossier_version IS NULL AND d.built_at IS NOT NULL');
        DB::statement('ALTER TABLE dossier_share_accesses ADD COLUMN IF NOT EXISTS dossier_item_id uuid');
        DB::statement("COMMENT ON COLUMN dossier_share_accesses.dossier_item_id IS '[SUN] RN-SUN-09: ítem del expediente que vio el inspector'");
        DB::statement('ALTER TABLE dossier_share_accesses DROP CONSTRAINT IF EXISTS dossier_share_accesses_action_check');
        DB::statement("ALTER TABLE dossier_share_accesses ADD CONSTRAINT dossier_share_accesses_action_check
                         CHECK (action IN ('created', 'approved', 'rejected', 'view', 'document', 'download', 'denied', 'revoked'))");
    }

    public function down(): void
    {
    }
};
