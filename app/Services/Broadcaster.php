<?php

namespace App\Services;

use App\Events\ProjectActivity;
use App\Http\Resources\AgentRunResource;
use App\Http\Resources\ApprovalResource;
use App\Http\Resources\RunEventResource;
use App\Http\Resources\WorkRequestResource;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\RunEvent;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Pushes dashboard updates; a websocket hiccup must never fail an agent run. */
class Broadcaster
{
    public function runEvent(AgentRun $run, RunEvent $event): void
    {
        $event->setRelation('run', $run);
        $this->send($run->workRequest->project_id, 'run.event', (new RunEventResource($event))->resolve());
    }

    public function run(AgentRun $run): void
    {
        $this->send($run->workRequest->project_id, 'run.updated', (new AgentRunResource($run->loadMissing('agent')))->resolve());
    }

    public function request(WorkRequest $request): void
    {
        $this->send($request->project_id, 'request.updated', (new WorkRequestResource($request))->resolve());
    }

    public function approval(Approval $approval): void
    {
        $this->send($approval->workRequest->project_id, 'approval.updated', (new ApprovalResource($approval))->resolve());
    }

    private function send(int $projectId, string $kind, array $data): void
    {
        try {
            broadcast(new ProjectActivity($projectId, $kind, $data));
        } catch (Throwable $e) {
            Log::warning('Ghost broadcast failed', ['kind' => $kind, 'error' => $e->getMessage()]);
        }
    }
}
