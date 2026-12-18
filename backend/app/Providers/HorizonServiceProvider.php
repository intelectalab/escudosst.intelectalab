<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * El tablero web de Horizon (/horizon) queda cerrado fuera de local: la API entra con token y no con sesión web, y el
     * estado de las colas ya se ve en Panel de la plataforma › Salud del sistema (cola por cola, Horizon activo o no y
     * tareas fallidas). En el servidor: «docker compose exec worker php artisan horizon:status».
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => false);
    }
}
