<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M-AUL §5: trainer_permissions.can_message_participants (SCR-AUL-13, el capacitador envía mensajes a los participantes
 * de su curso solo con este permiso) y M-VTA §5 external_learners.job_title (cargo declarado del participante externo,
 * que usa la regla de perfil similar de RN-AUL-24).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE trainer_permissions ADD COLUMN IF NOT EXISTS can_message_participants boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE external_learners ADD COLUMN IF NOT EXISTS job_title text');
        DB::statement("COMMENT ON COLUMN external_learners.job_title IS 'cargo declarado por el participante (perfil similar, RN-AUL-24)'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE trainer_permissions DROP COLUMN IF EXISTS can_message_participants');
        DB::statement('ALTER TABLE external_learners DROP COLUMN IF EXISTS job_title');
    }
};
