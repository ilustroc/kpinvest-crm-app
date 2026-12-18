<?php

namespace App\Providers;

use App\Services\Cartera\CosechaFondoResolver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CosechaFondoResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void {}
}
