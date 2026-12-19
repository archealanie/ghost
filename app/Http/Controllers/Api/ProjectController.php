<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ProjectStatsRequest;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Http\Controllers\Controller;
use App\Http\Requests\CheckEnvironmentRequest;
use App\Http\Requests\DestroyProjectRequest;
use App\Http\Requests\StoreFolderRequest;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Services\DashboardService;
use App\Services\ProjectStats;
use App\Services\GitService;
use App\Services\ProjectEnvironment;
use App\Services\ProjectOnboarder;
use App\Workflows\WorkflowRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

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
        $active = WorkRequest::with('project:id,name')->whereIn('status', RequestStatus::activeValues())->get();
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

    public function store(StoreProjectRequest $request, ProjectOnboarder $onboarder, WorkflowRunner $workflow): JsonResponse
    {
        $project = $onboarder->onboard(
            $request->validated('path'),
            $request->validated('name'),
            $request->validated('default_engine') ?? 'claude',
            $request->boolean('trust'),
            $request->boolean('git_init'),
        );

        // Brownfield: the architect documents the codebase into .aiw/, then you check it.
        if ($project->kind === 'brownfield' && $request->boolean('index', true)
            && $project->workRequests()->whereIn('status', RequestStatus::activeValues())->doesntExist()) {
            $workRequest = $project->workRequests()->create([
                'type' => RequestType::Onboarding,
                'workflow' => 'onboarding',
                'title' => 'Index '.$project->name,
                'body' => 'Document this existing codebase into .aiw/ (project-context.md, architecture.md, standards.md).',
                'engine_mode' => 'auto',
                'gates' => ['memory' => true],
                'budget_tokens' => config('ghost.default_budget_tokens'),
                'status' => RequestStatus::Queued,
            ]);
            $workflow->start($workRequest);
        }

        return (new ProjectResource($project))->response()->setStatusCode(201);
    }

    public function scan(Request $request, ProjectOnboarder $onboarder): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string', 'max:512']]);

        return response()->json(['data' => $onboarder->scan($data['path'])]);
    }

    /** Folder picker: subfolders of a folder under GHOST_PROJECTS_ROOT. */
    public function browse(Request $request, ProjectOnboarder $onboarder): JsonResponse
    {
        $data = $request->validate(['path' => ['nullable', 'string', 'max:512']]);

        return response()->json(['data' => $onboarder->browse($data['path'] ?? null)]);
    }

    /** Folder picker: a new empty folder, e.g. for a test project. */
    public function makeFolder(StoreFolderRequest $request, ProjectOnboarder $onboarder): JsonResponse
    {
        return response()->json(['data' => $onboarder->makeFolder($request->validated('parent'), $request->validated('name'))], 201);
    }

    /** The saved environment (no password) and what Ghost reads from the project's .env and compose file. */
    public function environment(Project $project, ProjectEnvironment $environment): JsonResponse
    {
        return response()->json(['data' => [
            'saved' => ProjectEnvironment::summary($project->environment),
            'suggested' => $environment->suggest($project),
        ]]);
    }

    /** Connect (or reconnect) the project's own database outside a run: checked first, then saved. */
    public function saveEnvironment(CheckEnvironmentRequest $request, Project $project, ProjectEnvironment $environment): ProjectResource
    {
        $connection = $request->validated('connection');
        $check = $environment->check($connection);
        if (! $check['ok']) {
            throw ValidationException::withMessages(['connection' => $check['message']]);
        }
        $environment->save($project, $connection);

        return new ProjectResource($project->fresh());
    }

    public function forgetEnvironment(Project $project): ProjectResource
    {
        $project->forceFill(['environment' => null])->save();

        return new ProjectResource($project);
    }

    /** Whether the app you open is older than the code (Organization banner). Null data: cannot tell. */
    public function appFreshness(Project $project, ProjectEnvironment $environment): JsonResponse
    {
        return response()->json(['data' => $environment->freshness($project)]);
    }

    /** "Test connection" on the environment card: tries it, saves nothing. */
    public function checkEnvironment(CheckEnvironmentRequest $request, Project $project, ProjectEnvironment $environment): JsonResponse
    {
        return response()->json(['data' => $environment->check($request->validated('connection'))]);
    }

    public function update(UpdateProjectRequest $request, Project $project): ProjectResource
    {
        $project->update($request->validated());

        return new ProjectResource($project);
    }

    /** Read-only Git panel: branch, HEAD, dirty files. Ghost never changes any of it. */
    /** Forget the project in Ghost (database only; the folder on disk is untouched). */
    public function destroy(DestroyProjectRequest $request, Project $project, ProjectOnboarder $onboarder): JsonResponse
    {
        return response()->json(['removed' => $onboarder->remove($project), 'name' => $project->name]);
    }

    public function git(Project $project, GitService $git): JsonResponse
    {
        return response()->json(['data' => $git->snapshot($project->path)]);
    }

    public function dashboard(Project $project, DashboardService $dashboard): JsonResponse
    {
        return response()->json(['data' => $dashboard->forProject($project)]);
    }

    /** Per-project dashboard: counters, bugs found, runs over time, documents. */
    public function stats(ProjectStatsRequest $request, Project $project, ProjectStats $stats): JsonResponse
    {
        return response()->json(['data' => $stats->forProject($project, $request->days(), $request->requestId())]);
    }
}
