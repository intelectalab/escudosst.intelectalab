<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-VTA RN-VTA-19 / SCR-VTA-09: el participante externo (comprador de cursos) también es titular de datos de la empresa
 * vendedora y puede ejercer sus derechos ARCO desde su portal. La solicitud queda en el mismo registro (arco_requests)
 * ligada al participante en lugar del trabajador.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE arco_requests ADD COLUMN IF NOT EXISTS external_learner_id uuid REFERENCES external_learners (id)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_arco_requests_external_learner ON arco_requests (external_learner_id)');
        DB::statement("COMMENT ON COLUMN arco_requests.external_learner_id IS '[TRB] Participante externo que pide (M-VTA RN-VTA-19); el trabajador va en worker_id'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE arco_requests DROP COLUMN IF EXISTS external_learner_id');
    }
};
