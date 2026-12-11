<?php

namespace App\Jobs;

use App\Enums\RequestStatus;
use App\Models\WorkRequest;
use App\Workflows\AdjustmentWorkflow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/** Runs on the worker container, which holds the agent CLIs. */
class RunWorkflowStep implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(
        public int $workRequestId,
        public string $step,
        public ?string $feedback = null,
    ) {
        $this->onQueue(config('ghost.agent_queue', 'agents'));
    }

    public function handle(AdjustmentWorkflow $workflow): void
    {
        $request = WorkRequest::with('project')->find($this->workRequestId);

        if ($request) {
            $workflow->runStep($request, $this->step, $this->feedback);
        }
    }

    public function failed(Throwable $e): void
    {
        WorkRequest::whereKey($this->workRequestId)->update([
            'status' => RequestStatus::Failed,
            'summary' => Str::limit("Step {$this->step} crashed: ".$e->getMessage(), 2000),
        ]);
    }
}
