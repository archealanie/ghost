<?php

namespace App\Jobs;

use App\Engines\EngineManager;
use App\Enums\RequestStatus;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A run paused because every engine was out of quota continues by itself once one is back. */
class ContinueAfterQuota implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $workRequestId) {}

    /**
     * Runs whose wait is over but that still wait: their delayed job was lost (Redis restarted without
     * saving). The scheduler calls this; the delayed job normally gets there first.
     */
    public static function sweep(): void
    {
        WorkRequest::where('status', RequestStatus::Paused)->get()
            ->filter(fn (WorkRequest $r) => $r->stateValue('hold.why') === 'quota' && $r->stateValue('hold.until')
                && CarbonImmutable::parse($r->stateValue('hold.until'))->lt(now()->subMinutes(3)))
            ->each(fn (WorkRequest $r) => self::dispatch($r->id));
    }

    public function handle(WorkflowRunner $workflow, EngineManager $engines): void
    {
        $request = WorkRequest::find($this->workRequestId);
        // Only a run still waiting for quota: you may have continued, stopped or paused it yourself since.
        if (! $request || $request->status !== RequestStatus::Paused || $request->stateValue('hold.why') !== 'quota') {
            return;
        }
        if ($engines->readyAgents() === [] && ($next = $engines->nextQuotaReset())) {
            // The new time keeps sweep() from queueing this run again while it waits.
            $request->putState(['hold.until' => $next->toIso8601String()]);
            if (config('queue.default') !== 'sync') {
                self::dispatch($request->id)->delay($next->addMinute());
            }

            return;
        }
        $workflow->resume($request);
    }
}
