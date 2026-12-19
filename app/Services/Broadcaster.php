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
use Illuminate\Support\Str;
use Throwable;

/** Pushes dashboard updates; a websocket hiccup must never fail an agent run. */
class Broadcaster
{
    /**
     * Reverb drops any message over its size limit (10 KB by default), which silently lost
     * approvals carrying a whole architecture doc. Bigger updates are shortened to fit and
     * marked _truncated, and the dashboard then fetches the full data over HTTP.
     */
    public function fit(array $data): array
    {
        $max = (int) config('ghost.broadcast_max_bytes', 8000);
        if (strlen((string) json_encode($data)) <= $max) {
            return $data;
        }

        foreach ([2000, 400, 80] as $limit) {
            $short = $this->shorten($data, $limit);
            if (strlen((string) json_encode($short + ['_truncated' => true])) <= $max) {
                return $short + ['_truncated' => true];
            }
        }

        // Still too big: only the top-level plain values (ids, status, titles), each kept short.
        $plain = array_map(fn ($v) => is_string($v) ? Str::limit($v, 80) : $v, array_filter($data, fn ($v) => ! is_array($v)));

        return $plain + ['_truncated' => true];
    }

    private function shorten(array $data, int $limit): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value) && mb_strlen($value) > $limit) {
                $data[$key] = Str::limit($value, $limit);
            } elseif (is_array($value)) {
                $data[$key] = $this->shorten($value, $limit);
            }
        }

        return $data;
    }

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
            broadcast(new ProjectActivity($projectId, $kind, $this->fit($data)));
        } catch (Throwable $e) {
            Log::warning('Ghost broadcast failed', ['kind' => $kind, 'error' => $e->getMessage()]);
        }
    }
}
