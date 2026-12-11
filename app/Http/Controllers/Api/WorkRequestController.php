<?php

namespace App\Http\Controllers\Api;

use App\Engines\Router;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ControlRequest;
use App\Http\Requests\StoreWorkRequestRequest;
use App\Http\Resources\WorkRequestResource;
use App\Models\Agent;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Services\Broadcaster;
use App\Services\RequestClassifier;
use App\Workflows\WorkflowDefinition;
use App\Workflows\WorkflowRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Throwable;

class WorkRequestController extends Controller
{
    /** Runs screen: every request, newest first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'project_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:20'],
            'type' => ['nullable', 'string', 'max:20'],
        ]);

        $requests = WorkRequest::query()
            ->with('project:id,name')
            ->withSum('runs as tokens_in_sum', 'tokens_in')
            ->withSum('runs as tokens_out_sum', 'tokens_out')
            ->withSum('runs as cost_sum', 'cost_usd')
            ->withCount('runs')
            ->when($filters['project_id'] ?? null, fn ($q, $v) => $q->where('project_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->latest('id')
            ->paginate(25);

        return WorkRequestResource::collection($requests);
    }

    public function store(StoreWorkRequestRequest $request, Project $project, RequestClassifier $classifier, WorkflowRunner $workflow, Broadcaster $broadcaster): JsonResponse
    {
        $body = $request->validated('body');
        $type = $this->type($request->validated('type'), $project, $body, $classifier);

        $workRequest = $project->workRequests()->create([
            'type' => $type,
            'workflow' => $type->workflow(),
            'title' => $request->validated('title') ?: Str::limit(Str::squish($body), 80),
            'body' => $body,
            'engine_mode' => $request->validated('engine_mode') ?? 'auto',
            'gates' => array_merge(config('ghost.gates'), $request->validated('gates') ?? []),
            'overrides' => ['agents' => $request->validated('agents') ?? []],
            'budget_tokens' => $request->validated('budget_tokens') ?? config('ghost.default_budget_tokens'),
            'status' => RequestStatus::Queued,
        ]);

        $broadcaster->request($workRequest);
        $workflow->start($workRequest);

        return (new WorkRequestResource($workRequest->fresh()))->response()->setStatusCode(201);
    }

    /** New request screen: which workflow, steps, and engine/tier per step, before you start. */
    public function preview(Request $request, Project $project, RequestClassifier $classifier, Router $router): JsonResponse
    {
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:20000'],
            'type' => ['nullable', 'string', 'in:auto,new_project,feature,adjustment,bugfix'],
            'engine_mode' => ['nullable', 'string'],
            'agents' => ['nullable', 'array'],
        ]);
        $type = $this->type($data['type'] ?? 'auto', $project, (string) ($data['body'] ?? ''), $classifier);
        $definition = WorkflowDefinition::load($type->workflow(), $project->path);

        $draft = new WorkRequest(['type' => $type, 'title' => 'preview', 'body' => (string) ($data['body'] ?? ''), 'engine_mode' => $data['engine_mode'] ?? 'auto', 'overrides' => ['agents' => $data['agents'] ?? []]]);
        $draft->setRelation('project', $project);
        $agents = Agent::all()->keyBy('key');

        $steps = collect($definition->steps)->map(function (array $step) use ($router, $draft, $agents) {
            $agent = $agents[$step['agent'] === 'developer' ? 'backend' : $step['agent']] ?? null;
            try {
                $route = $agent ? $router->resolve($draft, $step, $agent) : null;
            } catch (Throwable) {
                $route = null;
            }

            return [
                'id' => $step['id'],
                'agent' => $step['agent'],
                'gate' => $step['gate'] ?? ($step['verdict']['gate'] ?? null),
                'per_story' => (bool) ($step['per_story'] ?? false),
                'when' => $step['when'] ?? null,
                'engine' => $route?->engine,
                'tier' => $route?->tier,
                'model' => $route?->model,
            ];
        });

        return response()->json(['data' => [
            'type' => $type->value,
            'type_label' => $type->label(),
            'workflow' => $definition->toArray(),
            'steps' => $steps,
        ]]);
    }

    public function show(WorkRequest $workRequest): WorkRequestResource
    {
        return new WorkRequestResource($workRequest->load(['project:id,name', 'runs.agent', 'approvals']));
    }

    public function control(ControlRequest $request, WorkRequest $workRequest, string $action, WorkflowRunner $workflow): WorkRequestResource
    {
        abort_unless($workRequest->status->isActive(), 409, 'This run has already finished.');

        match ($action) {
            'pause' => $workflow->pause($workRequest),
            'resume' => $workflow->resume($workRequest),
            'stop' => $workflow->stop($workRequest),
            'message' => $workflow->message($workRequest, $request->validated('text')),
            'switch' => $workflow->switchEngine($workRequest, ($e = $request->validated('engine')) === 'auto' ? null : $e, $request->boolean('restart', true)),
        };

        return new WorkRequestResource($workRequest->fresh()->load(['runs.agent', 'approvals']));
    }

    private function type(?string $type, Project $project, string $body, RequestClassifier $classifier): RequestType
    {
        return $type && $type !== 'auto' ? RequestType::from($type) : $classifier->classify($project, $body);
    }
}
