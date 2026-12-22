<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de seguridad (22/12): las tablas inalterables (solo INSERT) rechazan también TRUNCATE, como el resto
 * (audit_logs, signatures, access_events…). Faltaba en dossier_share_accesses (historial del enlace del inspector,
 * RN-SUN-09), activity_reschedules y access_visits.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = ['dossier_share_accesses', 'activity_reschedules', 'access_visits'];

    public function up(): void
    {
        foreach (self::TABLES as $t) {
            DB::statement("drop trigger if exists trg_{$t}_no_truncate on {$t}");
            DB::statement("create trigger trg_{$t}_no_truncate before truncate on {$t} for each statement execute function trg_forbid_mutation()");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $t) {
            DB::statement("drop trigger if exists trg_{$t}_no_truncate on {$t}");
        }
    }
};
