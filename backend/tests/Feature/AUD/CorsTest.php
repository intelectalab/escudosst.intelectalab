<?php

// CORS: el navegador solo puede llamar a la API desde el dominio de la app, no desde cualquier sitio.

it('la API solo acepta el dominio de la app como origen', function () {
    $app = rtrim(config('escudo.frontend_url'), '/');
    $preflight = fn (string $origin) => $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
        'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);

    expect($preflight($app)->headers->get('Access-Control-Allow-Origin'))->toBe($app);
    $evil = $preflight('https://sitio-ajeno.example')->headers->get('Access-Control-Allow-Origin');
    expect($evil)->not->toBe('*')->and($evil)->not->toBe('https://sitio-ajeno.example');
});
