<?php

namespace App\Console\Commands;

use App\Core\Contracts\FileStorage;
use App\Core\Contracts\MedicalRepository;
use App\Modules\SUS\Services\BackupAgent;
use App\Modules\SUS\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/**
 * Prueba rápida después de cada despliegue (deploy/escudo.sh update, docs/15 §8): confirma que la versión nueva quedó
 * conectada y completa. No escribe datos de negocio: solo lee, y usa un archivo y una clave de caché temporales que borra.
 * Sale con 1 si algo falla, para que el despliegue lo muestre.
 */
class SmokeCheck extends Command
{
    protected $signature = 'escudo:smoke';

    protected $description = 'Prueba rápida después del despliegue: bases, migraciones, Redis, archivos y llaves';

    private int $failed = 0;

    public function handle(): int
    {
        if (config('escudo.program') === 'copias') {
            $this->copies();

            return $this->finish();
        }
        $this->check('Base principal (aplicación)', fn () => DB::connection('pgsql')->selectOne('select 1 as ok')->ok === 1);
        $this->check('Base principal (panel de la plataforma)', fn () => DB::connection('platform')->selectOne('select 1 as ok')->ok === 1);
        $this->check('Base médica separada', fn () => app(MedicalRepository::class)->db()->selectOne('select 1 as ok')->ok === 1);
        $this->check('Migraciones de la base principal al día', function () {
            $pending = array_diff($this->files('main', '*.php'), $this->applied('platform', 'migrations', 'migration'));

            return $pending === [] ?: 'pendientes: '.implode(', ', $pending);
        });
        $this->check('Migraciones de la base médica al día', function () {
            $files = $this->files('medical', '*.sql');
            if ($files === []) {
                return true;
            }
            $pending = array_diff($files, $this->applied('medical', 'medical_migrations', 'migration'));

            return $pending === [] ?: 'pendientes: '.implode(', ', $pending);
        });
        $this->check('Redis (caché y colas)', function () {
            $key = 'escudo:smoke:'.Str::random(12);
            Cache::put($key, 'ok', 60);
            $v = Cache::get($key);
            Cache::forget($key);

            return $v === 'ok';
        });
        foreach (['local' => 'Archivos de las empresas', 'backups' => 'Carpeta de copias de seguridad'] as $disk => $label) {
            $this->check("{$label} (se puede escribir)", function () use ($disk) {
                $path = '.smoke-'.Str::random(12);
                app(FileStorage::class)->put($disk, $path, 'ok');
                $ok = app(FileStorage::class)->get($disk, $path) === 'ok';
                app(FileStorage::class)->delete($disk, $path);

                return $ok;
            });
        }
        $keys = ['APP_KEY' => config('app.key'), 'FIELD_KEY' => config('escudo.fields.key'), 'MEDICAL_FIELD_KEY' => config('escudo.medical.field_key')];
        if (BackupAgent::remote()) {
            // Las llaves de las copias no están aquí: las tiene y las revisa el programa de copias.
            $this->check('Llaves configuradas (aplicación, campos y datos médicos)', fn () => $this->keys($keys));
            $this->check('Programa de copias en marcha', fn () => BackupAgent::state()['alive'] ?: 'no responde');
        } else {
            $this->check('Llaves configuradas (aplicación, campos, datos médicos y copias)', fn () => $this->keys($keys + $this->backupKeys()));
        }

        return $this->finish();
    }

    /** Lo que revisa el programa de copias: sus usuarios, sus llaves y que pueda crear las bases de la prueba de restauración. */
    private function copies(): void
    {
        foreach (BackupService::TARGETS as $target => $label) {
            $c = config('database.connections.'.($target === 'medical' ? 'medical' : 'pgsql'));
            $this->check("Copias: lee la {$label}", fn () => $this->role($c, BackupService::reader($target), $c['database'], 'rolbypassrls'));
            $p = $target === 'medical' ? 'medical_' : '';
            $this->check("Prueba de restauración: puede crear bases temporales ({$label})", fn () => $this->role($c,
                ['username' => config("escudo.backups.restore.{$p}username"), 'password' => config("escudo.backups.restore.{$p}password")], 'postgres', 'rolcreatedb'));
        }
        $this->check('Llaves de las copias', fn () => $this->keys($this->backupKeys()) === true && app(BackupService::class)->keysReady() ?: 'faltan o no son válidas');
    }

    /** Entra con ese usuario y comprueba que tiene el permiso y que no es superusuario. */
    private function role(array $c, array $login, string $database, string $flag): bool|string
    {
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$database}", (string) $login['username'], (string) $login['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r = $pdo->query("select {$flag} as ok, rolsuper from pg_roles where rolname = current_user")->fetch(PDO::FETCH_ASSOC);
        if ($r['rolsuper'] && config('escudo.program') !== '') {
            return 'es superusuario';
        }

        return $r['ok'] || $r['rolsuper'] ?: 'le falta el permiso';
    }

    /** @return array<string, mixed> */
    private function backupKeys(): array
    {
        return ['BACKUP_KEY' => config('escudo.backups.key'), 'BACKUP_MEDICAL_KEY' => config('escudo.backups.medical_key')];
    }

    /** @param array<string, mixed> $keys */
    private function keys(array $keys): bool|string
    {
        $missing = array_keys(array_filter($keys, fn ($v) => empty($v)));

        return $missing === [] ?: 'faltan: '.implode(', ', $missing);
    }

    private function finish(): int
    {
        $this->newLine();
        if ($this->failed > 0) {
            $this->error("Prueba rápida: {$this->failed} con falla. Revisa arriba antes de dar por buena la versión.");

            return self::FAILURE;
        }
        $this->info('Prueba rápida: todo bien.');

        return self::SUCCESS;
    }

    /** @param callable(): (bool|string) $fn  true = bien; false o un texto = falla (el texto explica). */
    private function check(string $label, callable $fn): void
    {
        try {
            $r = $fn();
        } catch (Throwable $e) {
            $r = Str::limit($e->getMessage(), 180);
        }
        if ($r === true) {
            $this->line("  OK     {$label}");

            return;
        }
        $this->failed++;
        $this->line("  FALLA  {$label}".(is_string($r) ? "  ({$r})" : ''));
    }

    /** @return list<string> nombres de migración (sin extensión) de database/migrations/{dir} */
    private function files(string $dir, string $pattern): array
    {
        return array_map(fn ($f) => pathinfo($f, PATHINFO_FILENAME), glob(database_path("migrations/{$dir}/{$pattern}")) ?: []);
    }

    /** @return list<string> */
    private function applied(string $connection, string $table, string $column): array
    {
        return array_map(fn ($m) => pathinfo((string) $m, PATHINFO_FILENAME), DB::connection($connection)->table($table)->pluck($column)->all());
    }
}
