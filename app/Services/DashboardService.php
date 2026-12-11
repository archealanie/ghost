<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Engines\EngineManager;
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
        $current = $project->workRequests()
            ->with(['runs.agent', 'approvals'])
            ->latest('id')
            ->first();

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
            'approvals' => ApprovalResource::collection($pending),
            'activity' => AgentRunResource::collection($recentRuns),
            'stream' => RunEventResource::collection($stream),
        ];
    }
}
