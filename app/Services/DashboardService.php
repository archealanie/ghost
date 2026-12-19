<?php

namespace App\Services;

use App\Engines\EngineManager;
use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Http\Resources\AgentResource;
use App\Http\Resources\AgentRunResource;
use App\Http\Resources\ApprovalResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\RunEventResource;
use App\Http\Resources\WorkRequestResource;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\Project;
use App\Models\RunEvent;

/** Everything the Organization screen needs in one payload; realtime deltas follow over Reverb. */
class DashboardService
{
    public function __construct(private EngineManager $engines) {}

    public function forProject(Project $project): array
    {
        // The request in flight wins; a request you queued behind it is not "current" until it starts.
        $current = $project->workRequests()
            ->with(['runs.agent', 'approvals'])
            ->whereIn('status', RequestStatus::activeValues())
            ->latest('id')
            ->first()
            ?? $project->workRequests()
                ->with(['runs.agent', 'approvals'])
                ->where('status', '!=', RequestStatus::Waiting)
                ->latest('id')
                ->first();
        $waiting = $project->workRequests()->where('status', RequestStatus::Waiting)->orderBy('id')->get(['id', 'title', 'created_at']);

        $recentRuns = AgentRun::query()
            ->whereHas('workRequest', fn ($q) => $q->where('project_id', $project->id))
            ->with('agent')
            ->latest('id')
            ->limit(30)
            ->get();

        $streamRun = $recentRuns->first();
        $stream = $streamRun
            ? RunEvent::where('agent_run_id', $streamRun->id)->latest('id')->limit(200)->get()
                ->each(fn ($e) => $e->setRelation('run', $streamRun))
                ->reverse()->values()
            : collect();

        $pending = Approval::query()
            ->where('status', ApprovalStatus::Pending)
            ->whereHas('workRequest', fn ($q) => $q->where('project_id', $project->id))
            ->latest('id')
            ->get();

        return [
            'project' => new ProjectResource($project),
            'agents' => AgentResource::collection(Agent::orderBy('sort')->get()),
            'engines' => $this->engines->available(),
            'current_request' => $current ? new WorkRequestResource($current) : null,
            'phase_presets' => app(PhasePresets::class)->list(),
            'waiting' => $waiting->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'created_at' => $r->created_at?->toIso8601String()]),
            'approvals' => ApprovalResource::collection($pending),
            'activity' => AgentRunResource::collection($recentRuns),
            'stream' => RunEventResource::collection($stream),
        ];
    }
}
