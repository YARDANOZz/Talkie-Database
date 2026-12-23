<?php

namespace App\Providers;

use Illuminate\Support\Facades\URL;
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
        if ($this->app->runningUnitTests()) {
            return;
        }

        $appUrl = (string) config('app.url');
        $shouldForceHttps = $this->app->environment('production')
            || (bool) env('FORCE_HTTPS', false)
            || str_starts_with($appUrl, 'https://');

        if ($shouldForceHttps) {
            URL::forceScheme('https');
        }
    }
}
