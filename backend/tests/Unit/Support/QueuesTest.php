<?php

use App\Core\Support\ReencryptColumnJob;
use App\Modules\IAA\AiRequestJob;
use App\Modules\SUN\BuildDossierJob;
use App\Modules\TRB\ImportWorkersJob;

/*
 * docs/15 §2.2: Horizon con colas separadas (default, notifications, sync, pdf, imports, ai, medical), la médica aparte.
 */

it('cada trabajo va a su cola', function () {
    expect((new ReencryptColumnJob('t', 'c', true))->queue)->toBe('default')
        ->and((new AiRequestJob('r', 'c', 'u', 'talk', 'x'))->queue)->toBe('ai')
        ->and((new BuildDossierJob('d', 'c', 'u'))->queue)->toBe('pdf')
        ->and((new ImportWorkersJob('i', 'u', [], 'create', []))->queue)->toBe('imports');
});

it('Horizon atiende todas las colas y la médica tiene su propio supervisor', function () {
    $supervisors = config('horizon.defaults');
    $queues = collect($supervisors)->flatMap(fn ($s) => $s['queue'])->all();
    expect($queues)->toEqualCanonicalizing(['default', 'notifications', 'sync', 'ai', 'pdf', 'imports', 'medical'])
        ->and(collect($supervisors)->filter(fn ($s) => in_array('medical', $s['queue'], true))->first()['queue'])->toBe(['medical'])
        ->and(array_keys(config('horizon.environments')))->toContain('production', 'local');
});

it('ningún trabajo se repite mientras sigue corriendo (retry_after mayor que todos los tiempos)', function () {
    $retry = config('queue.connections.redis.retry_after');
    foreach (config('horizon.defaults') as $name => $s) {
        expect($s['timeout'])->toBeLessThan($retry, "supervisor {$name}");
    }
    foreach ([ReencryptColumnJob::class, AiRequestJob::class, BuildDossierJob::class, ImportWorkersJob::class] as $job) {
        $timeout = (new ReflectionClass($job))->getProperty('timeout')->getDefaultValue();
        $queue = ['ReencryptColumnJob' => 'default', 'AiRequestJob' => 'ai', 'BuildDossierJob' => 'pdf', 'ImportWorkersJob' => 'imports'][class_basename($job)];
        $sup = collect(config('horizon.defaults'))->first(fn ($s) => in_array($queue, $s['queue'], true));
        expect($timeout)->toBeLessThan($sup['timeout'], $job);
    }
});
