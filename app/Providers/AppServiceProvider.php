<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('app.public_tunnel')) {
            // Public links always serve built assets, even when local Vite is running.
            $this->app->make(\Illuminate\Foundation\Vite::class)
                ->useHotFile(storage_path('app/private/public-tunnel/disabled-vite.hot'));
        }
    }
}
