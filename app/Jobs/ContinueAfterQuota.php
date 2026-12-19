<?php

namespace App\Jobs;

use App\Engines\EngineManager;
use App\Enums\RequestStatus;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A run paused because every engine was out of quota continues by itself once one is back. */
class ContinueAfterQuota implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $workRequestId) {}

    public function handle(WorkflowRunner $workflow, EngineManager $engines): void
    {
        $request = WorkRequest::find($this->workRequestId);
        // Only a run still waiting for quota: you may have continued, stopped or paused it yourself since.
        if (! $request || $request->status !== RequestStatus::Paused || $request->stateValue('hold.why') !== 'quota') {
            return;
        }
        if ($engines->readyAgents() === [] && ($next = $engines->nextQuotaReset())) {
            if (config('queue.default') !== 'sync') {
                self::dispatch($request->id)->delay($next->addMinute());
            }

            return;
        }
        $workflow->resume($request);
    }
}
