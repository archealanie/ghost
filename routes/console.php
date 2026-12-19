<?php

use App\Jobs\EngineAuthJob;
use App\Jobs\RunHealthCheck;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Re-check engines every 15 minutes on the worker queue (the CLIs live in the worker image).
Schedule::job(new RunHealthCheck)->everyFifteenMinutes();

// Keep the Engines screen's sign-in state fresh (engine-auth container).
Schedule::job(new EngineAuthJob('status'))->everyFifteenMinutes();
