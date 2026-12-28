<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Migraciones de la base médica: cada database/migrations/medical/*.sql que no figure en medical_migrations se aplica una sola vez, en
 * una transacción y como dueño de las tablas médicas. La corre deploy/escudo.sh en el programa de mantenimiento, el único con esa
 * clave. Deben ser idempotentes: una instalación nueva ya trae database/schema_medical.sql y luego pasa por aquí.
 */
class MedicalMigrate extends Command
{
    protected $signature = 'escudo:medical-migrate';

    protected $description = 'Aplica las migraciones pendientes de la base médica';

    public function handle(): int
    {
        $db = DB::connection('medical_owner');
        $db->unprepared('CREATE TABLE IF NOT EXISTS medical_migrations (migration text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now());
                         GRANT SELECT ON medical_migrations TO escudo_med_app;');
        $applied = $db->table('medical_migrations')->pluck('migration')->all();
        foreach (glob(database_path('migrations/medical/*.sql')) ?: [] as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            if (in_array($name, $applied, true)) {
                continue;
            }
            $db->transaction(function () use ($db, $file, $name) {
                $db->unprepared((string) file_get_contents($file));
                $db->table('medical_migrations')->insert(['migration' => $name]);
            });
            $this->info("Base médica: {$name}");
        }
        $this->info('Base médica al día.');

        return self::SUCCESS;
    }
}
