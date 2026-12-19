<?php

namespace App\Providers;

use App\Services\GhostSettings;
use Illuminate\Support\Facades\Queue;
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
        // Settings page values over the config/.env defaults: now, and before every job, so
        // long-running workers pick up a change without a restart.
        $settings = $this->app->make(GhostSettings::class);
        $settings->apply();
        Queue::before(fn () => $settings->apply());
    }
}
