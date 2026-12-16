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
        // Produksi berjalan di belakang Cloudflare (TLS di edge, origin http).
        // Paksa skema https agar redirect/URL yang dihasilkan tidak jatuh ke http
        // (penyebab login 302 → http lalu session dianggap hilang).
        if (! $this->app->runningInConsole() && $this->app->environment('production')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }
    }
}
