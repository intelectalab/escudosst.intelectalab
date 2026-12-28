<?php

namespace App\Modules\SUS\Services;

use App\Core\Contracts\FileStorage;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Copias de seguridad lógicas cifradas (docs/15 §9, docs/10 §8).
 *
 * - Volcado con pg_dump (formato personalizado, comprimido) usando el rol escudo_backup: solo lectura, lee todas las
 *   filas aunque tengan RLS. Base principal y médica por separado.
 * - Los archivos subidos y los archivos médicos se empaquetan con tar (cada uno aparte) y se cifran con la llave de su base.
 * - Se cifra antes de salir del servidor con libsodium (XChaCha20-Poly1305 por bloques). Llaves distintas para la
 *   base principal (BACKUP_KEY) y la médica (BACKUP_MEDICAL_KEY), distintas también de APP_KEY. Sin la llave no se
 *   puede leer: hay que guardarla fuera del servidor (docs/10: copia offline custodiada por dos personas).
 * - Se guarda en el disco escudo.backups.disk (local en desarrollo; bucket de respaldos con bloqueo de objetos en
 *   producción) y se borra al pasar escudo.backups.retention_days.
 * - Copia externa: si BACKUP_S3_* está configurado, el archivo cifrado se sube también a un almacenamiento compatible
 *   con S3 (Backblaze B2 u otro) y allí se borra al pasar BACKUP_REMOTE_RETENTION_DAYS (RemoteBackupStore).
 * - Cada copia queda en backup_runs (resultado, tamaño, huella sha256 del archivo cifrado).
 *
 * Esto es la copia lógica diaria. La copia física con WAL continuo (recuperación a un punto en el tiempo) la hace
 * pgBackRest dentro del contenedor pg-main (compose.prod.yml; «escudo.sh pitr-info», «pitr-backup» y «pitr-test»).
 */
class BackupService
{
    /** Cabecera del archivo cifrado: identifica el formato y la versión. */
    private const MAGIC = "ESCUDOBK1\n";

    private const CHUNK = 1024 * 1024;

    public const TARGETS = ['main' => 'Base principal', 'medical' => 'Base médica'];

    /** Archivos subidos (documentos, fotos, PDF) y archivos médicos: se empaquetan con tar y se cifran igual que las bases. */
    public const FILE_TARGETS = ['files' => 'Archivos subidos', 'medical_files' => 'Archivos médicos'];

    /** @return array<string, string> todo lo que se respalda */
    public static function all(): array
    {
        return self::TARGETS + self::FILE_TARGETS;
    }

    public function __construct(private RemoteBackupStore $remote) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('platform');
    }

    /** Hace la copia de una base. Devuelve el id del registro. Nunca lanza: el fallo queda registrado. */
    public function run(string $target, string $trigger = 'schedule', ?string $actor = null): string
    {
        $id = $this->db()->selectOne(
            'insert into backup_runs (target, trigger, requested_by) values (?, ?, ?) returning id',
            [$target, $trigger, $actor]
        )->id;
        $dump = tempnam(sys_get_temp_dir(), 'bk');
        $enc = $dump.'.enc';
        try {
            isset(self::FILE_TARGETS[$target]) ? $this->archive($target, $dump) : $this->dump($target, $dump);
            $this->encrypt($dump, $enc, $this->key($target));
            $disk = (string) config('escudo.backups.disk');
            $path = sprintf('%s/%s/escudo-%s-%s.%s.enc', $target, now()->format('Y/m'), $target, now()->format('Ymd-His'), isset(self::FILE_TARGETS[$target]) ? 'tar.gz' : 'dump');
            $stream = fopen($enc, 'rb');
            app(FileStorage::class)->writeStream($disk, $path, $stream);
            is_resource($stream) && fclose($stream);
            $this->db()->update(
                "update backup_runs set status = 'ok', finished_at = now(), disk = ?, path = ?, size_bytes = ?, sha256 = ? where id = ?",
                [$disk, $path, filesize($enc), hash_file('sha256', $enc), $id]
            );
            $this->uploadRemote($id, $path, $enc);
        } catch (\Throwable $e) {
            Log::error('Copia de seguridad fallida', ['target' => $target, 'run' => $id, 'error' => $e->getMessage()]);
            $this->db()->update(
                "update backup_runs set status = 'failed', finished_at = now(), error = ? where id = ?",
                [mb_substr($this->clean($e->getMessage()), 0, 500), $id]
            );
        } finally {
            @unlink($dump);
            @unlink($enc);
        }

        return $id;
    }

    /** Copia de todas las bases y limpieza por retención. */
    public function runAll(string $trigger = 'schedule', ?string $actor = null): void
    {
        foreach (array_keys(self::all()) as $t) {
            $this->run($t, $trigger, $actor);
        }
        $this->prune();
    }

    /** Borra las copias más antiguas que la retención (el registro queda con deleted_at). */
    public function prune(): int
    {
        $days = (int) config('escudo.backups.retention_days');
        $old = $this->db()->select(
            "select id, disk, path from backup_runs where status = 'ok' and deleted_at is null and started_at < now() - make_interval(days => ?)",
            [$days]
        );
        foreach ($old as $r) {
            try {
                app(FileStorage::class)->delete($r->disk, $r->path);   // con bloqueo de objetos, el bucket lo impide hasta que vence
                $this->db()->update('update backup_runs set deleted_at = now() where id = ?', [$r->id]);
            } catch (\Throwable $e) {
                Log::warning('No se pudo borrar una copia vencida', ['run' => $r->id, 'error' => $e->getMessage()]);
            }
        }

        $this->pruneRemote();

        return count($old);
    }

    /**
     * Sube la copia cifrada al almacenamiento externo (S3/B2). Sin configurar se omite en silencio (remote_status =
     * skipped). Si falla, la copia local sigue siendo buena: solo se registra el error de la copia externa.
     */
    private function uploadRemote(string $id, string $path, string $file): void
    {
        if (! $this->remote->configured()) {
            $this->db()->update("update backup_runs set remote_status = 'skipped' where id = ?", [$id]);

            return;
        }
        try {
            $this->remote->put($path, $file);
            $this->db()->update(
                "update backup_runs set remote_status = 'ok', remote_key = ?, remote_uploaded_at = now(), remote_error = null where id = ?",
                [$path, $id]
            );
        } catch (\Throwable $e) {
            Log::error('No se pudo subir la copia al almacenamiento externo', ['run' => $id, 'error' => $e->getMessage()]);
            $this->db()->update(
                "update backup_runs set remote_status = 'failed', remote_error = ? where id = ?",
                [mb_substr($this->clean($e->getMessage()), 0, 500), $id]
            );
        }
    }

    /**
     * Borra del almacenamiento externo las copias más antiguas que BACKUP_REMOTE_RETENTION_DAYS. Mira lo que hay
     * realmente en el bucket (por base), no solo los registros. Con bloqueo de objetos el bucket puede negarse hasta
     * que vence: se reintenta en la próxima limpieza.
     */
    public function pruneRemote(): int
    {
        if (! $this->remote->configured()) {
            return 0;
        }
        $limit = time() - $this->remote->retentionDays() * 86400;
        $deleted = 0;
        foreach (array_keys(self::all()) as $t) {
            try {
                $objects = $this->remote->list($t.'/');
            } catch (\Throwable $e) {
                Log::warning('No se pudieron listar las copias externas', ['target' => $t, 'error' => $e->getMessage()]);

                continue;
            }
            foreach ($objects as $o) {
                if ($o['last_modified'] <= 0 || $o['last_modified'] >= $limit) {
                    continue;
                }
                try {
                    $this->remote->delete($o['key']);
                    $this->db()->update('update backup_runs set remote_deleted_at = now() where remote_key = ? and remote_deleted_at is null', [$o['key']]);
                    $deleted++;
                } catch (\Throwable $e) {
                    Log::warning('No se pudo borrar una copia externa vencida', ['key' => $o['key'], 'error' => $e->getMessage()]);
                }
            }
        }

        return $deleted;
    }

    /** Estado para el panel y los avisos: última copia buena por base, si está atrasada y las últimas ejecuciones. */
    public function status(): array
    {
        $maxAge = (int) config('escudo.backups.max_age_hours');
        $targets = [];
        foreach (self::all() as $t => $label) {
            $last = $this->db()->selectOne("select started_at, finished_at, size_bytes from backup_runs where target = ? and status = 'ok' order by started_at desc limit 1", [$t]);
            $lastRun = $this->db()->selectOne('select status, started_at, error from backup_runs where target = ? order by started_at desc limit 1', [$t]);
            $targets[] = [
                'target' => $t,
                'label' => $label,
                'last_ok_at' => $last?->finished_at,
                'last_size_bytes' => $last?->size_bytes,
                'last_status' => $lastRun?->status,
                'last_error' => $lastRun?->status === 'failed' ? $lastRun->error : null,
                'overdue' => ! $last || strtotime($last->finished_at) < time() - $maxAge * 3600,
            ];
        }

        return [
            'targets' => $targets,
            'runs' => $this->db()->select(
                'select r.id, r.target, r.trigger, r.status, r.started_at, r.finished_at, r.size_bytes, r.sha256, r.error, r.path, r.deleted_at, r.remote_status, r.remote_uploaded_at, r.remote_deleted_at, u.full_name as requested_by
                   from backup_runs r left join users u on u.id = r.requested_by order by r.started_at desc limit 30'
            ),
            'config' => [
                'disk' => config('escudo.backups.disk'),
                'retention_days' => (int) config('escudo.backups.retention_days'),
                'daily_at' => config('escudo.backups.daily_at'),
                'max_age_hours' => $maxAge,
                // En producción las llaves las tiene solo el programa de copias: el resto pregunta por su estado.
                'keys_ready' => BackupAgent::remote() ? BackupAgent::state()['keys_ready'] : $this->keysReady(),
                'service_ok' => ! BackupAgent::remote() || BackupAgent::state()['alive'],
            ],
            'remote' => $this->remoteStatus(),
        ];
    }

    /** Estado de la copia externa para el panel: si está configurada, destino, retención y última subida. */
    private function remoteStatus(): array
    {
        // Si la copia externa se configuró en el servidor (BACKUP_S3_*), sus claves las tiene solo el programa de copias.
        $r = BackupAgent::remote() && ! $this->remote->configured() ? BackupAgent::state()['remote'] : $this->remoteSummary();
        $configured = $r['configured'];
        $lastOk = $this->db()->selectOne("select remote_uploaded_at from backup_runs where remote_status = 'ok' order by remote_uploaded_at desc limit 1");
        $last = $this->db()->selectOne("select remote_status, remote_error from backup_runs where remote_status in ('ok', 'failed') order by started_at desc limit 1");

        return [
            'configured' => $configured,
            'destination' => $r['destination'],
            'retention_days' => $r['retention_days'],
            'last_upload_at' => $lastOk?->remote_uploaded_at,
            'last_status' => $configured ? $last?->remote_status : null,
            'last_error' => $configured && $last?->remote_status === 'failed' ? $last->remote_error : null,
            'source' => $r['source'],
            'message' => $configured ? null : 'Copia externa sin configurar: las copias solo quedan en el servidor.',
        ];
    }

    /** @return array{configured: bool, destination: ?string, retention_days: int, source: ?string} sin claves */
    public function remoteSummary(): array
    {
        return ['configured' => $this->remote->configured(), 'destination' => $this->remote->describe(), 'retention_days' => $this->remote->retentionDays(), 'source' => $this->remote->source()];
    }

    /** Descifra un archivo de copia (para restaurar). Lanza si la llave no corresponde o el archivo fue alterado. */
    public function decrypt(string $in, string $out, string $target): void
    {
        $key = $this->key($target);
        $src = fopen($in, 'rb') ?: throw new RuntimeException('No se pudo abrir el archivo cifrado.');
        $dst = fopen($out, 'wb') ?: throw new RuntimeException('No se pudo crear el archivo de salida.');
        try {
            if (fread($src, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('El archivo no es una copia de EscudoSST.');
            }
            $header = fread($src, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $tag = 0;
            while (! feof($src)) {
                $len = unpack('N', (string) fread($src, 4))[1] ?? 0;
                if ($len === 0) {
                    break;
                }
                $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, (string) fread($src, $len));
                if ($res === false) {
                    throw new RuntimeException('La llave no corresponde o el archivo fue alterado.');
                }
                [$plain, $tag] = $res;
                fwrite($dst, $plain);
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    break;
                }
            }
            if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                throw new RuntimeException('El archivo está incompleto.');
            }
        } finally {
            fclose($src);
            fclose($dst);
        }
    }

    // ---------------------------------------------------------------- Apoyo

    /** @return array{username: string, password: string} usuario de solo lectura que ve todas las filas; cada base tiene el suyo */
    public static function reader(string $target): array
    {
        $p = $target === 'medical' ? 'medical_' : '';

        return ['username' => (string) config("escudo.backups.{$p}db_username"), 'password' => (string) config("escudo.backups.{$p}db_password")];
    }

    /** ¿Hay una copia o una prueba de restauración en marcha (menos de 3 horas)? */
    public function running(): bool
    {
        return (bool) $this->db()->selectOne("select exists (select 1 from backup_runs where status = 'running' and started_at > now() - interval '3 hours')
                                                  or exists (select 1 from backup_restore_tests where status = 'running' and started_at > now() - interval '3 hours') as r")->r;
    }

    /** Llaves de cifrado puestas y válidas en este programa. */
    public function keysReady(): bool
    {
        return $this->hasKey('main') && $this->hasKey('medical');
    }

    private function dump(string $target, string $file): void
    {
        $c = config('database.connections.'.($target === 'medical' ? 'medical' : 'pgsql'));
        ['username' => $user, 'password' => $pass] = self::reader($target);
        if ($pass === '') {
            throw new RuntimeException('Falta '.($target === 'medical' ? 'DB_MEDICAL_BACKUP_PASSWORD' : 'DB_BACKUP_PASSWORD').' en el servidor.');
        }
        $result = Process::timeout((int) config('escudo.backups.timeout_seconds'))
            ->env(['PGPASSWORD' => $pass, 'PGSSLMODE' => $c['sslmode'] ?? 'prefer'])
            // Con dueños y permisos: la restauración real (./deploy/escudo.sh restore) deja la base igual, sin rehacerlos a mano.
            ->run(['pg_dump', '--format=custom', '--compress=6',
                '--host='.$c['host'], '--port='.$c['port'], '--username='.$user, '--dbname='.$c['database'], '--file='.$file]);
        if (! $result->successful()) {
            throw new RuntimeException('pg_dump falló: '.trim($result->errorOutput() ?: $result->output()));
        }
        if (! is_file($file) || filesize($file) === 0) {
            throw new RuntimeException('pg_dump no generó el archivo.');
        }
    }

    /** Empaqueta los archivos subidos (sin las copias ni los médicos, que van aparte) o los archivos médicos. */
    private function archive(string $target, string $file): void
    {
        $root = $target === 'medical_files' ? storage_path('app/private/medical') : storage_path('app/private');
        if (! is_dir($root)) {
            throw new RuntimeException('No existe la carpeta de archivos que se debe respaldar.');
        }
        $cmd = ['tar', '--create', '--gzip', '--file='.$file, '--directory='.$root];
        if ($target === 'files') {
            array_push($cmd, '--exclude=./backups', '--exclude=./medical', '--exclude=./restore-tests');
        }
        $cmd[] = '.';
        $result = Process::timeout((int) config('escudo.backups.timeout_seconds'))->run($cmd);
        if (! $result->successful()) {
            throw new RuntimeException('tar falló: '.trim($result->errorOutput() ?: $result->output()));
        }
        if (! is_file($file) || filesize($file) === 0) {
            throw new RuntimeException('tar no generó el archivo.');
        }
    }

    private function encrypt(string $in, string $out, string $key): void
    {
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        fwrite($dst, self::MAGIC.$header);
        $size = filesize($in);
        $read = 0;
        do {
            $chunk = (string) fread($src, self::CHUNK);
            $read += strlen($chunk);
            $last = $read >= $size;
            $tag = $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
            fwrite($dst, pack('N', strlen($cipher)).$cipher);
        } while (! $last);
        fclose($src);
        fclose($dst);
    }

    private function key(string $target): string
    {
        $medical = in_array($target, ['medical', 'medical_files'], true);
        $raw = (string) config($medical ? 'escudo.backups.medical_key' : 'escudo.backups.key');
        $key = str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : false;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('Falta la llave de cifrado de copias ('.($medical ? 'BACKUP_MEDICAL_KEY' : 'BACKUP_KEY').') o no es válida.');
        }

        return $key;
    }

    private function hasKey(string $target): bool
    {
        try {
            $this->key($target);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Quita contraseñas o cadenas de conexión de un mensaje de error antes de guardarlo. */
    private function clean(string $msg): string
    {
        foreach ([(string) config('escudo.backups.db_password'), (string) config('escudo.backups.medical_db_password'), $this->remote->secretForRedaction()] as $secret) {
            if ($secret !== '') {
                $msg = str_replace($secret, '***', $msg);
            }
        }

        return $msg;
    }
}
