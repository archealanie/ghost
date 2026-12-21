<?php

namespace App\Jobs;

use App\Services\EngineAuth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Process;

/**
 * Runs on the worker's engine-auth process, which has the CLIs and their login volumes but never runs agent jobs,
 * so signing in does not wait behind a long agent run.
 */
class EngineAuthJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    /** @param 'status'|'login'|'logout' $action */
    public function __construct(public string $action, public ?string $engine = null, public ?string $session = null)
    {
        $this->onQueue(config('ghost.auth_queue', 'engine-auth'));
    }

    public function handle(EngineAuth $auth): void
    {
        match ($this->action) {
            'status' => $auth->refresh(),
            'logout' => $auth->logout($this->engine),
            // The login waits for you in the browser for up to 15 minutes: run it detached, not in this job.
            'login' => Process::path(base_path())->run(sprintf(
                'setsid nohup php artisan ghost:engine-login %s %s > /dev/null 2>&1 &',
                escapeshellarg($this->engine),
                escapeshellarg($this->session),
            )),
        };
    }
}
