<?php

namespace App\Providers;

use App\Support\Timbrado\Timbrador;
use App\Support\Timbrado\TimbradorPruebas;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Timbrado de CFDI: por ahora solo el de pruebas; aquí se conectará el PAC
        $this->app->bind(Timbrador::class, fn () => match (config('sifac.timbrado')) {
            default => new TimbradorPruebas,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
