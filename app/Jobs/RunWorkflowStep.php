<?php

namespace App\Jobs;

use App\Enums\RequestStatus;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;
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

    public function handle(WorkflowRunner $workflow): void
    {
        $request = WorkRequest::with('project')->find($this->workRequestId);

        if ($request) {
            $workflow->runStep($request, $this->step, $this->feedback);
        }
    }

    /** A crash never ends the run: it pauses with the reason, and "continue" picks the step up again. */
    public function failed(Throwable $e): void
    {
        $request = WorkRequest::with('project')->find($this->workRequestId);
        if (! $request) {
            return;
        }
        try {
            app(WorkflowRunner::class)->holdAfterCrash($request, $this->step, $this->feedback, $e);
        } catch (Throwable) {
            $request->forceFill(['status' => RequestStatus::Paused, 'pending_step' => $this->step, 'pending_feedback' => $this->feedback,
                'summary' => Str::limit("Ghost hit an error on {$this->step}: ".$e->getMessage(), 2000)])->save();
        }
    }
}
