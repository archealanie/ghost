<?php

namespace App\Jobs;

use App\Services\HealthCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Runs on the worker container, where the CLIs are installed. */
class RunHealthCheck implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue(config('ghost.agent_queue', 'agents'));
    }

    public function handle(HealthCheck $health): void
    {
        $health->run();
    }
}
