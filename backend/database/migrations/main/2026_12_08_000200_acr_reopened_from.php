<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-ACR RN-ACR-05: la acción nueva que nace de una «no eficaz» queda vinculada a ella (reopened_from_id), como pide la
 * tabla corrective_actions de la ficha. Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public const SQL = <<<'SQL'
ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS reopened_from_id uuid REFERENCES corrective_actions (id);
COMMENT ON COLUMN corrective_actions.reopened_from_id IS 'acción no eficaz de la que nace esta (RN-ACR-05)';
CREATE INDEX IF NOT EXISTS idx_corrective_actions_reopened_from_id ON corrective_actions (reopened_from_id) WHERE reopened_from_id IS NOT NULL;
SQL;

    public function up(): void
    {
        DB::unprepared(self::SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE corrective_actions DROP COLUMN IF EXISTS reopened_from_id;');
    }
};
