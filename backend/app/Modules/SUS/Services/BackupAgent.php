<?php

namespace App\Modules\SUS\Services;

use App\Core\Http\ApiProblem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Programa de copias (docs/10 §2, docs/15 §9). En producción las copias y sus pruebas las hace un contenedor aparte («copias»), el
 * único con las llaves de las copias y los usuarios que leen las bases completas. Los botones del panel le dejan el pedido en Redis y
 * él lo atiende en segundos. El pedido es texto simple (qué, cuál base, quién) que aquí se valida: no ejecuta nada que venga de fuera.
 * En desarrollo (ESCUDO_PROGRAM vacío) la API hace la copia ella misma.
 */
final class BackupAgent
{
    private const REQUESTS = 'escudo:copias:pedidos';

    private const STATE = 'escudo:copias:estado';

    private const BEAT = 'escudo:copias:latido';

    /** Sin noticias en este tiempo (segundos), el programa de copias está detenido. */
    private const ALIVE = 180;

    /** ¿Las copias las hace otro programa? */
    public static function remote(): bool
    {
        return in_array(config('escudo.program'), ['api', 'worker', 'programador'], true);
    }

    /** Deja el pedido de un botón del panel. */
    public static function request(string $kind, string $target, ?string $actor): void
    {
        if (! self::state()['alive']) {
            throw new ApiProblem(503, 'backup_service_down', 'Las copias no responden', 'El programa de copias está detenido. Avisa al equipo técnico e inténtalo de nuevo.');
        }
        Redis::rpush(self::REQUESTS, json_encode(['kind' => $kind, 'target' => $target, 'actor' => $actor]));
    }

    /** Atiende los pedidos y avisa que sigue vivo, durante los segundos indicados. */
    public function serve(int $seconds): void
    {
        $until = time() + $seconds;
        do {
            $this->publish();
            $raw = Redis::lpop(self::REQUESTS);
            is_string($raw) ? $this->handle($raw) : sleep(2);
        } while (time() < $until);
    }

    public function handle(string $raw): void
    {
        $r = json_decode($raw, true);
        $kind = $r['kind'] ?? null;
        $target = $r['target'] ?? null;
        $actor = $r['actor'] ?? null;
        if (! in_array($kind, ['backup', 'restore_test'], true) || ! in_array($target, ['all', 'main', 'medical'], true) || ($actor !== null && ! Str::isUuid($actor))) {
            Log::warning('Pedido de copia no válido: se descarta');

            return;
        }
        if ($kind === 'backup') {
            app(BackupService::class)->runAll('manual', $actor);

            return;
        }
        $tests = app(BackupRestoreTestService::class);
        $target === 'all' ? $tests->runAll('manual', $actor) : $tests->run($target, 'manual', $actor);
    }

    public function publish(): void
    {
        $svc = app(BackupService::class);
        Redis::setex(self::STATE, 3600, json_encode(['at' => time(), 'keys_ready' => $svc->keysReady(), 'restore_ready' => BackupRestoreTestService::ready(), 'remote' => $svc->remoteSummary()]));
    }

    /** Latido de las tareas programadas de este programa (copia diaria, prueba semanal, vigilante). */
    public static function beat(): void
    {
        Redis::setex(self::BEAT, 3600, (string) time());
    }

    /** @return array{alive: bool, keys_ready: bool, restore_ready: bool, remote: array{configured: bool, destination: ?string, retention_days: int, source: ?string}} */
    public static function state(): array
    {
        $s = json_decode((string) Redis::get(self::STATE), true) ?: [];
        // Mientras hace una copia larga no publica su estado, pero sus tareas programadas siguen latiendo.
        $last = max((int) ($s['at'] ?? 0), (int) Redis::get(self::BEAT));
        $alive = $s !== [] && $last > time() - self::ALIVE;

        return ['alive' => $alive, 'keys_ready' => (bool) ($s['keys_ready'] ?? true), 'restore_ready' => (bool) ($s['restore_ready'] ?? true),
            'remote' => $s['remote'] ?? ['configured' => false, 'destination' => null, 'retention_days' => (int) config('escudo.backups.remote.retention_days'), 'source' => null]];
    }

    /** Para el control de salud del contenedor y el vigilante: las dos partes (pedidos y tareas programadas) siguen andando. */
    public static function healthy(int $minutes): bool
    {
        $limit = time() - $minutes * 60;
        $s = json_decode((string) Redis::get(self::STATE), true) ?: [];

        return (int) Redis::get(self::BEAT) > $limit && ((int) ($s['at'] ?? 0) > $limit || app(BackupService::class)->running());
    }
}
