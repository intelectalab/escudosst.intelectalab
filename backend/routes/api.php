<?php

use Illuminate\Support\Facades\Route;

/*
| API REST /api/v1 (docs/08-api.md). Cada módulo define sus rutas en
| app/Modules/<CÓDIGO>/routes.php (docs/01-arquitectura.md §6).
*/

Route::prefix('v1')->group(function () {
    foreach (glob(app_path('Modules/*/routes.php')) as $moduleRoutes) {
        require $moduleRoutes;
    }
});

// API pública para integraciones de terceros (docs/08 §1, docs/09 §7): versión en la ruta; un cambio incompatible es /v2.
Route::prefix('public/v1')->group(app_path('Modules/API/public_routes.php'));
