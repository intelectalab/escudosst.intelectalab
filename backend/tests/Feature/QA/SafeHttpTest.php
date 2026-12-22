<?php

// Ethical hacking (SSRF): las direcciones que escribe un usuario (Nubefact, webhooks, Moodle, CRM) no pueden apuntar a la
// red interna del servidor ni a la dirección de metadatos de la nube, y no se siguen redirecciones.

use App\Core\Support\SafeHttp;
use App\Modules\API\Webhooks;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Http;

it('rechaza direcciones internas, sin https o con usuario y acepta las de internet', function () {
    foreach ([
        'http://api.nubefact.com/x', 'https://127.0.0.1/x', 'https://169.254.169.254/latest/meta-data', 'https://10.0.0.5/',
        'https://172.18.0.3:9000/', 'https://192.168.1.1/', 'https://100.64.0.1/', 'https://0.0.0.0/', 'https://[::1]/',
        'https://[::ffff:127.0.0.1]/', 'https://[fd00::1]/', 'https://localhost/', 'https://redis:6379/', 'https://pg-main/',
        'https://api.local.internal/', 'https://usuario:clave@ejemplo.pe/', 'javascript:alert(1)', 'file:///etc/passwd',
    ] as $url) {
        expect(fn () => SafeHttp::check($url))->toThrow(RuntimeException::class);
    }
    expect(SafeHttp::check('https://1.1.1.1/dns')[2])->toBe('1.1.1.1')
        ->and(SafeHttp::check('https://api.nubefact.test/api/v1/demo')[0])->toBe('api.nubefact.test');   // sin DNS: solo en pruebas
});

it('un webhook hacia la red interna no se envía y la prueba no devuelve el cuerpo de la respuesta', function () {
    Http::fake(['*' => Http::response('<h1>panel interno secreto</h1>', 500)]);
    $d = (object) ['id' => (string) Str::uuid7(), 'webhook_id' => (string) Str::uuid7(), 'event_code' => 'x', 'request_body' => '{}', 'attempt' => 0,
        'target_url' => 'https://169.254.169.254/latest/meta-data', 'secret' => 'abc'];
    $db = Mockery::mock(ConnectionInterface::class)->shouldIgnoreMissing();
    $db->shouldReceive('selectOne')->andReturn((object) ['value' => 6, 'is_active' => true, 'failure_count' => 1, 'name' => 'prueba']);
    Webhooks::send($db, $d);
    Http::assertNothingSent();

    $d->target_url = 'https://hooks.cliente.test/recibir';
    $errors = [];
    $db2 = Mockery::mock(ConnectionInterface::class)->shouldIgnoreMissing();
    $db2->shouldReceive('selectOne')->andReturn((object) ['value' => 6, 'is_active' => true, 'failure_count' => 1, 'name' => 'prueba']);
    $db2->shouldReceive('update')->andReturnUsing(function ($sql, $b) use (&$errors) {
        $errors = array_merge($errors, array_filter($b, 'is_string'));

        return 1;
    });
    Webhooks::send($db2, $d);
    expect(implode(' ', $errors))->not->toContain('panel interno secreto')->toContain('HTTP 500');
});
