<?php

// CORS: la API solo acepta llamadas del navegador desde el dominio de la app (FRONTEND_URL). Si hiciera falta otro
// origen (por ejemplo un dominio de marca blanca verificado), se agrega en CORS_ALLOWED_ORIGINS separado por comas.
// Las llamadas de servidor a servidor (webhooks, pasarelas, Moodle) no pasan por CORS.

$origins = array_filter(array_map(
    fn ($o) => rtrim(trim($o), '/'),
    [env('FRONTEND_URL', 'http://localhost:3000'), ...explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))]
));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_unique($origins)),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['Content-Disposition', 'X-Trace-Id'],
    'max_age' => 600,
    // docs/10 §5: la sesión de la web viaja en una cookie protegida; en desarrollo la API está en otro puerto.
    'supports_credentials' => true,
];
