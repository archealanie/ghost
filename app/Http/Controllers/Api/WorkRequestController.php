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
use App\Services\ContinueIntent;
use App\Services\GitService;
use App\Services\PhasePresets;
use App\Services\RequestClassifier;
use App\Services\StoryPlanner;
use App\Workflows\WorkflowDefinition;
use App\Workflows\WorkflowRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
            // status=active: everything still in flight (queued, running, paused, waiting on you).
            ->when($filters['status'] ?? null, fn ($q, $v) => $v === 'active'
                ? $q->whereIn('status', RequestStatus::activeValues())
                : $q->where('status', $v))
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->latest('id')
            ->paginate(25);

        return WorkRequestResource::collection($requests);
    }

    public function store(StoreWorkRequestRequest $request, Project $project, RequestClassifier $classifier, WorkflowRunner $workflow, Broadcaster $broadcaster, ContinueIntent $continue): JsonResponse
    {
        $body = $request->validated('body');

        // "continue", "retry"… means an earlier run: continue it when Ghost is sure, else ask which one.
        if ($request->validated('intent') !== 'new' && ! $request->boolean('queue') && ($intent = $continue->resolve($project, $body))) {
            if ($intent['action'] === 'continue') {
                $workflow->continueRun($intent['request']);

                return (new WorkRequestResource($intent['request']->fresh()))->additional(['continued' => true])->response()->setStatusCode(200);
            }

            return response()->json([
                'message' => $intent['reason'],
                'hint' => 'continue',
                'choices' => $intent['choices'],
            ], 409);
        }

        $type = $this->type($request->validated('type'), $project, $body, $classifier);
        $definition = WorkflowDefinition::load($type->workflow(), $project->path);
        // A question or a local setup is one step: your run options (presets, ticked phases) are for building.
        $phases = $type->singleStep() ? null : $this->phases($request->validated('phases'), $request->validated('phase_preset'), $definition);
        // Only reachable with queue=true (the form request refuses a busy project otherwise).
        $waiting = $project->workRequests()->whereIn('status', RequestStatus::activeValues())->exists();

        $workRequest = $project->workRequests()->create([
            'type' => $type,
            'workflow' => $type->workflow(),
            'phases' => $phases,
            'diff_base' => $request->validated('diff_base'),
            // Your choice for this request, else the project's (remembered from your last choice).
            'suggest_git' => $request->validated('suggest_git') ?? $project->suggest_git ?? true,
            'title' => $request->validated('title') ?: Str::limit(Str::squish($body), 80),
            'body' => $body,
            'attachments' => $request->validated('attachments') ?: null,
            'engine_mode' => $request->validated('engine_mode') ?? 'auto',
            'gates' => array_merge(config('ghost.gates'), $project->run_defaults['gates'] ?? [], $request->validated('gates') ?? []),
            'overrides' => ['agents' => $request->validated('agents') ?? []] + $this->presetRules($type, $request->validated('phases'), $request->validated('phase_preset')),
            'budget_tokens' => $request->validated('budget_tokens') ?? $project->run_defaults['budget_tokens'] ?? config('ghost.default_budget_tokens'),
            'status' => $waiting ? RequestStatus::Waiting : RequestStatus::Queued,
        ]);

        if ($request->has('suggest_git')) {
            $project->forceFill(['suggest_git' => $request->boolean('suggest_git')])->save();
        }

        // Remember the phase choice for this project's next request.
        if ($request->has('phases') || $request->filled('phase_preset')) {
            $project->forceFill(['default_phases' => ['preset' => $request->validated('phase_preset') ?? ($phases === null ? 'full' : 'custom'), 'steps' => $request->validated('phases')]])->save();
        }

        $broadcaster->request($workRequest);
        if (! $waiting) {
            $workflow->start($workRequest);
        }

        return (new WorkRequestResource($workRequest->fresh()))->response()->setStatusCode(201);
    }

    /**
     * Which workflow, steps, and engine/tier per step a request would use, before you start. Without a
     * project (Tuning) it is Ghost's own flow: an empty Project is injected, so no project overrides apply.
     */
    public function preview(Request $request, Project $project, RequestClassifier $classifier, Router $router): JsonResponse
    {
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:20000'],
            'type' => ['nullable', 'string', 'in:auto,new_project,feature,adjustment,bugfix,question'],
            'engine_mode' => ['nullable', 'string'],
            'agents' => ['nullable', 'array'],
            'phases' => ['nullable', 'array'],
            'phases.*' => ['string'],
            'developers' => ['nullable', 'array'],
            'developers.*' => ['string', Rule::in(StoryPlanner::DEVELOPERS)],
        ]);
        $project->path ??= '';
        $type = $this->type($data['type'] ?? 'auto', $project, (string) ($data['body'] ?? ''), $classifier);
        $definition = WorkflowDefinition::load($type->workflow(), $project->path);

        $draft = new WorkRequest(['type' => $type, 'title' => 'preview', 'body' => (string) ($data['body'] ?? ''), 'engine_mode' => $data['engine_mode'] ?? 'auto', 'overrides' => ['agents' => $data['agents'] ?? []]]);
        $draft->setRelation('project', $project);
        $agents = Agent::all()->keyBy('key');

        // Selected steps: what you sent, else this project's remembered choice, else everything.
        $selected = array_key_exists('phases', $data) ? $data['phases'] : ($project->default_phases['steps'] ?? null);
        $selected = $selected === null ? null : array_values(array_intersect($definition->stepIds(), $selected));
        if ($selected === []) {
            $selected = null; // remembered steps that do not exist in this workflow
        }

        $developer = StoryPlanner::onlyDeveloper($data['developers'] ?? null) ?? 'backend';
        $steps = collect($definition->steps)->map(function (array $step) use ($router, $draft, $agents, $selected, $developer, $type) {
            $agent = $agents[$step['agent'] === 'developer' ? $developer : $step['agent']] ?? null;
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
                'mode' => $step['mode'] ?? 'read',
                'selected' => $selected === null || in_array($step['id'], $selected, true) || WorkRequest::scaffoldsAnyway($type, $step['id'], $selected),
            ];
        });

        return response()->json(['data' => [
            'type' => $type->value,
            'type_label' => $type->label(),
            'workflow' => $definition->toArray(),
            'steps' => $steps,
            'presets' => $definition->presets(),
            'default_phases' => $project->default_phases,
        ]]);
    }

    public function show(WorkRequest $workRequest): WorkRequestResource
    {
        return new WorkRequestResource($workRequest->load(['project:id,name', 'runs.agent', 'approvals']));
    }

    public function control(ControlRequest $request, WorkRequest $workRequest, string $action, WorkflowRunner $workflow): WorkRequestResource
    {
        // A request you queued: start it now (when nothing else runs) or drop it with stop.
        if ($workRequest->status === RequestStatus::Waiting) {
            abort_unless(in_array($action, ['start', 'stop'], true), 409, 'This request is queued and has not started.');
            if ($action === 'start') {
                abort_if($workRequest->project->workRequests()->whereIn('status', RequestStatus::activeValues())->exists(), 409, 'Another request is running in this project. Stop it first or wait.');
                $workflow->startWaiting($workRequest);
            } else {
                $workRequest->forceFill(['status' => RequestStatus::Stopped])->save();
            }

            return new WorkRequestResource($workRequest->fresh()->load(['runs.agent', 'approvals']));
        }
        // Continue a failed or stopped run where it ended.
        if ($action === 'continue') {
            abort_unless(WorkflowRunner::canContinue($workRequest), 409, 'This run has nothing to continue.');
            abort_if($workRequest->project->workRequests()->whereKeyNot($workRequest->id)->whereIn('status', RequestStatus::activeValues())->exists(), 409, 'Another request is running in this project. Stop it first or wait.');
            $workflow->continueRun($workRequest);

            return new WorkRequestResource($workRequest->fresh()->load(['runs.agent', 'approvals']));
        }
        abort_unless($workRequest->status->isActive(), 409, 'This run has already finished.');
        abort_if($action === 'start', 409, 'This request has already started.');

        match ($action) {
            'pause' => $workflow->pause($workRequest),
            'resume' => $workflow->resume($workRequest),
            'stop' => $workflow->stop($workRequest),
            'message' => $workflow->message($workRequest, $request->validated('text')),
            'switch' => $workflow->switchEngine($workRequest, ($e = $request->validated('engine')) === 'auto' ? null : $e, $request->boolean('restart', true)),
        };

        return new WorkRequestResource($workRequest->fresh()->load(['runs.agent', 'approvals']));
    }

    /** Git facts for a request's card (e.g. after Stop): read-only, Ghost runs none of the suggested commands. */
    public function git(WorkRequest $workRequest, GitService $git): JsonResponse
    {
        $path = $workRequest->project->path;
        $snapshot = $git->snapshot($path);
        $baseline = $workRequest->stateValue('baseline');
        $changes = $snapshot['repo'] && is_array($baseline) ? $git->changesSince($path, $baseline) : null;

        return response()->json(['data' => $snapshot + [
            'start_branch' => $workRequest->start_branch,
            'start_head' => $workRequest->start_head,
            // null: the run started before Ghost kept a snapshot, so its changes can't be told apart from yours.
            'changes' => $changes,
            'undo' => $changes === null ? [] : $git->undoCommands($changes),
            'commits_since' => $snapshot['repo'] && $workRequest->start_head ? $git->commitsSince($path, $workRequest->start_head) : null,
        ]]);
    }

    /**
     * Steps to run: the ids you ticked, else your preset narrowed to this workflow (the composer
     * sends only a preset because "Ghost decides" picks the workflow later).
     *
     * @return list<string>|null null = every step
     */
    private function phases(?array $phases, ?string $preset, WorkflowDefinition $definition): ?array
    {
        if ($phases === null && $preset && $preset !== 'custom') {
            $option = app(PhasePresets::class)->get($preset);
            $steps = $option['steps'] ?? null;
            if ($steps === null) {
                return null;
            }
            $phases = array_values(array_intersect($definition->stepIds(), $steps));
            if ($phases === []) {
                throw ValidationException::withMessages(['phase_preset' => 'The '.$definition->name.' workflow has no step for "'.($option['label'] ?? $preset).'". Its steps: '.implode(', ', $definition->stepIds()).'.']);
            }
        }
        if ($phases === null) {
            return null;
        }
        $unknown = array_diff($phases, $definition->stepIds());
        if ($unknown) {
            throw ValidationException::withMessages(['phases' => 'Not steps of the '.$definition->name.' workflow: '.implode(', ', $unknown).'. Its steps: '.implode(', ', $definition->stepIds()).'.']);
        }
        // Keep workflow order; all steps picked is the full cycle.
        $ordered = array_values(array_intersect($definition->stepIds(), $phases));

        return count($ordered) === count($definition->steps) ? null : $ordered;
    }

    /** Run rules a preset carries (Quick fix: QA also checks the diff; a saved option: who builds). Only when you picked it. */
    private function presetRules(RequestType $type, ?array $phases, ?string $preset): array
    {
        if ($type->singleStep() || $phases !== null || ! $preset || $preset === 'custom') {
            return [];
        }
        $option = app(PhasePresets::class)->get($preset) ?? [];

        return array_filter(['quick' => ($option['quick'] ?? false) ?: null, 'developers' => $option['developers'] ?? null], fn ($v) => $v !== null);
    }

    private function type(?string $type, Project $project, string $body, RequestClassifier $classifier): RequestType
    {
        return $type && $type !== 'auto' ? RequestType::from($type) : $classifier->classify($project, $body);
    }
}
