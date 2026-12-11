<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Services\DashboardService;
use App\Services\ProjectOnboarder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProjectController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $projects = Project::query()
            ->withCount('workRequests')
            ->with(['latestRequest' => fn ($q) => $q->withCount(['approvals as pending_approvals_count' => fn ($a) => $a->where('status', 'pending')])])
            ->orderBy('name')
            ->get();

        return ProjectResource::collection($projects)->additional(['meta' => $this->overview()]);
    }

    /** Header stats for the Projects screen. */
    private function overview(): array
    {
        $today = now()->startOfDay();
        $active = WorkRequest::with('project:id,name')->whereIn('status', ['queued', 'running', 'needs_approval', 'paused'])->get();
        $waiting = Approval::with('workRequest.project:id,name')->where('status', 'pending')->get();
        $usage = AgentRun::where('created_at', '>=', $today)->selectRaw('COALESCE(SUM(tokens_in),0) as tin, COALESCE(SUM(tokens_out),0) as tout, COALESCE(SUM(cost_usd),0) as cost')->first();

        return [
            'active_runs' => $active->count(),
            'active_projects' => $active->pluck('project.name')->unique()->values(),
            'waiting' => $waiting->count(),
            'waiting_projects' => $waiting->pluck('workRequest.project.name')->unique()->values(),
            'tokens_in' => (int) $usage->tin,
            'tokens_out' => (int) $usage->tout,
            'api_spend' => round((float) $usage->cost, 2),
        ];
    }

    public function store(StoreProjectRequest $request, ProjectOnboarder $onboarder): JsonResponse
    {
        $project = $onboarder->onboard(
            $request->validated('path'),
            $request->validated('name'),
            $request->validated('default_engine') ?? 'claude',
            $request->boolean('trust'),
        );

        return (new ProjectResource($project))->response()->setStatusCode(201);
    }

    public function scan(Request $request, ProjectOnboarder $onboarder): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string', 'max:512']]);

        return response()->json(['data' => $onboarder->scan($data['path'])]);
    }

    public function dashboard(Project $project, DashboardService $dashboard): JsonResponse
    {
        return response()->json(['data' => $dashboard->forProject($project)]);
    }
}
