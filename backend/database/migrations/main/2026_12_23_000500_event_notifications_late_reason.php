<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decisión 22/12 (ACC): la notificación a la autoridad puede registrarse con una fecha anterior a «ahora» (se notificó
 * y se registra después), pero entonces se pide el motivo. Lo exige EventRules; aquí solo se agrega la columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table event_notifications add column if not exists late_reason text');
        DB::statement("comment on column event_notifications.late_reason is 'motivo de registrar la notificación con una fecha anterior al momento del registro'");
    }

    public function down(): void
    {
        DB::statement('alter table event_notifications drop column if exists late_reason');
    }
};
