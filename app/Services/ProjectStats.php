<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RunStatus;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\Learning;
use App\Models\Project;
use App\Models\WorkRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The per-project dashboard: counters, bugs caught by the check steps, runs over time,
 * work per agent and engine, and the documents kept in the project's .aiw/ folder.
 *
 * "Bugs found" counts check rounds that sent work back (review or security CHANGES,
 * tests FAIL) plus bugfix requests; it never parses full outputs, only the stored verdicts.
 */
class ProjectStats
{
    public const RANGES = [7, 30, 90];

    /** Which .aiw/ folder a document belongs to, as the dashboard groups them. */
    private const DOC_GROUPS = [
        'core' => 'Project memory',
        'adr' => 'Decisions (ADR)',
        'runs' => 'Run documents',
        'templates' => 'Templates',
        'attachments' => 'Attachments',
        'index' => 'Code index',
    ];

    public function __construct(private ProjectMemory $memory) {}

    /**
     * @param  int|null  $days  null means all time
     * @param  int|null  $requestId  whose tickets to show; default the project's current (latest) request
     */
    public function forProject(Project $project, ?int $days = null, ?int $requestId = null): array
    {
        $tz = config('ghost.timezone', 'Asia/Manila');
        $since = $days ? CarbonImmutable::now($tz)->startOfDay()->subDays($days - 1) : null;

        $requests = WorkRequest::query()
            ->where('project_id', $project->id)
            ->when($since, fn (Builder $q) => $q->where('created_at', '>=', $since->utc()))
            ->get(['id', 'type', 'title', 'status', 'created_at', 'updated_at']);

        $runs = AgentRun::query()
            ->select(['id', 'work_request_id', 'agent_id', 'step', 'engine', 'model', 'status', 'verdict', 'findings',
                'tokens_in', 'tokens_cached', 'tokens_out', 'cost_usd', 'started_at', 'finished_at', 'created_at'])
            ->with(['agent:id,key,name', 'workRequest:id,title,type'])
            ->whereIn('work_request_id', WorkRequest::query()->select('id')->where('project_id', $project->id))
            ->when($since, fn (Builder $q) => $q->where('created_at', '>=', $since->utc()))
            ->orderBy('id')
            ->get();

        $rounds = $runs->filter(fn (AgentRun $r) => in_array($r->step, ReviewFindings::CHECK_STEPS, true));
        $sentBack = $rounds->filter(fn (AgentRun $r) => $r->status === RunStatus::Succeeded && in_array($r->verdict, ReviewFindings::SENT_BACK, true));
        $bugfixes = $requests->filter(fn ($r) => $r->type === RequestType::Bugfix)->count();

        $documents = $this->documents($project);

        return [
            'project' => ['id' => $project->id, 'name' => $project->name, 'path' => $project->path, 'stack' => $project->stack, 'kind' => $project->kind],
            'range' => ['days' => $days, 'since' => $since?->toDateString(), 'timezone' => $tz],
            'counters' => [
                'requests' => [
                    'total' => $requests->count(),
                    'completed' => $requests->where('status', RequestStatus::Completed)->count(),
                    'active' => $requests->filter(fn ($r) => $r->status->isActive())->count(),
                    'failed' => $requests->filter(fn ($r) => in_array($r->status, [RequestStatus::Failed, RequestStatus::Stopped, RequestStatus::Rejected], true))->count(),
                ],
                'runs' => [
                    'total' => $runs->count(),
                    'succeeded' => $runs->where('status', RunStatus::Succeeded)->count(),
                    'failed' => $runs->where('status', RunStatus::Failed)->count(),
                    'stopped' => $runs->where('status', RunStatus::Stopped)->count(),
                ],
                'bugs' => [
                    'total' => $sentBack->count() + $bugfixes,
                    'review' => $sentBack->where('step', 'review')->count(),
                    'tests' => $sentBack->where('step', 'test')->count(),
                    'security' => $sentBack->where('step', 'security')->count(),
                    'verify' => $sentBack->where('step', 'verify')->count(),
                    'bugfix_requests' => $bugfixes,
                ],
                'documents' => [
                    'total' => count($documents),
                    'adr' => collect($documents)->where('group', 'adr')->count(),
                    'runs' => collect($documents)->where('group', 'runs')->count(),
                ],
                'tokens' => [
                    'in' => (int) $runs->sum('tokens_in'),
                    'cached' => (int) $runs->sum('tokens_cached'),
                    'out' => (int) $runs->sum('tokens_out'),
                    'cost_usd' => round((float) $runs->sum('cost_usd'), 4),
                ],
                'agent_seconds' => (int) $runs->sum(fn (AgentRun $r) => $this->seconds($r)),
                'lessons' => Learning::where('project_id', $project->id)->count(),
                'approvals' => [
                    'total' => Approval::whereHas('workRequest', fn ($q) => $q->where('project_id', $project->id))->count(),
                    'pending' => Approval::where('status', ApprovalStatus::Pending)->whereHas('workRequest', fn ($q) => $q->where('project_id', $project->id))->count(),
                ],
            ],
            'daily' => $this->daily($runs, $sentBack, $since, $tz),
            'checks' => $this->checks($rounds),
            'by_agent' => $this->byAgent($runs),
            'by_engine' => $this->byEngine($runs),
            'by_type' => $requests->groupBy(fn ($r) => $r->type->value)
                ->map(fn ($g, $type) => ['type' => $type, 'label' => $g->first()->type->label(), 'count' => $g->count()])
                ->sortByDesc('count')->values(),
            'findings' => $sentBack->sortByDesc('id')->take(8)->map(fn (AgentRun $r) => [
                'run_id' => $r->id,
                'request_id' => $r->work_request_id,
                'request' => $r->workRequest?->title,
                'step' => $r->step,
                'agent' => $r->agent?->name,
                'verdict' => $r->verdict,
                'findings' => $r->findings ?? [],
                'at' => ($r->finished_at ?? $r->created_at)?->toIso8601String(),
            ])->values(),
            'recent_requests' => $requests->sortByDesc('id')->take(8)->map(fn ($r) => [
                'id' => $r->id,
                'title' => $r->title,
                'type' => $r->type->value,
                'status' => $r->status->value,
                'runs' => $runs->where('work_request_id', $r->id)->count(),
                'tokens' => (int) $runs->where('work_request_id', $r->id)->sum(fn ($x) => $x->tokens_in + $x->tokens_out),
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
            'documents' => $this->documentGroups($documents),
            'tickets' => $this->tickets($project, $requestId),
        ];
    }

    /**
     * The stories (tickets) of one request with where each one is: done, in progress, waiting on
     * you, failed, stopped or to do, plus its fix rounds, check results and bugs found.
     */
    public function tickets(Project $project, ?int $requestId = null): array
    {
        $withStories = fn (Builder $q) => $q->where('project_id', $project->id)->whereJsonLength('state->stories', '>', 0);
        $request = $requestId
            ? WorkRequest::query()->where('project_id', $project->id)->find($requestId)
            : $this->currentRequest($project);

        $choices = WorkRequest::query()->tap($withStories)->latest('id')->limit(15)->get(['id', 'title', 'status', 'created_at'])
            ->map(fn ($r) => $this->choice($r, true));
        // The current request is always a choice, also when it has no tickets (an adjustment, or steps without planning).
        $now = $this->currentRequest($project);
        if ($now && ! $choices->contains('id', $now->id)) {
            $choices->prepend($this->choice($now, false));
        }
        $choices = $choices->values();

        if (! $request) {
            return ['request' => null, 'stories' => [], 'choices' => $choices];
        }

        $stories = $request->stateValue('stories', []);
        $current = (int) $request->stateValue('story', 0);
        $runs = $request->runs()->with('agent:id,key,name')
            ->get(['id', 'agent_id', 'step', 'story', 'status', 'verdict', 'findings', 'tokens_in', 'tokens_cached', 'tokens_out', 'started_at', 'finished_at'])
            ->groupBy('story');
        $weight = (float) config('ghost.cached_token_weight', 0.1);
        $active = $request->status->isActive();
        $finished = $request->status === RequestStatus::Completed;
        // Outside the story steps (plan and architecture before, docs after) the current story is not being worked on.
        $inStories = in_array($request->current_step, ['implement', 'review', 'test', 'security', 'diagnose', 'refine'], true);

        $list = [];
        foreach ($stories as $i => $story) {
            $n = $story['n'];
            $own = $runs->get($n, collect())->sortBy('id')->values();
            $checks = $own->filter(fn ($r) => in_array($r->step, ReviewFindings::CHECK_STEPS, true) && $r->status === RunStatus::Succeeded);
            $sentBack = $checks->filter(fn ($r) => in_array($r->verdict, ReviewFindings::SENT_BACK, true));
            $last = fn (string $step) => $own->where('step', $step)->last();
            $running = $own->first(fn ($r) => in_array($r->status, [RunStatus::Running, RunStatus::Queued], true));

            $state = match (true) {
                $i < $current, $finished => 'done',
                $i > $current => 'todo',
                ! $inStories && ! $running => $own->isEmpty() ? 'todo' : 'done',
                $running !== null => 'in_progress',
                $request->status === RequestStatus::NeedsApproval => 'waiting',
                // Held by Ghost (fix ladder ran out, out of quota, needs you): never shown as failed.
                $request->status === RequestStatus::Paused => 'paused',
                $request->status === RequestStatus::Failed => 'failed',
                in_array($request->status, [RequestStatus::Stopped, RequestStatus::Rejected], true) => 'stopped',
                $active => 'in_progress',
                default => $own->isEmpty() ? 'todo' : 'done',
            };

            $list[] = [
                'n' => $n,
                'title' => $story['title'],
                'parts' => $story['parts'] ?? [$n],
                'file' => $story['file'] ? $request->runDir().'/'.$story['file'] : null,
                'security' => (bool) ($story['security'] ?? false),
                'state' => $state,
                'step' => $running?->step ?? ($state === 'in_progress' ? $request->current_step : null),
                'agent' => ($running ?? $own->where('step', 'implement')->last())?->agent?->name,
                'rounds' => $own->where('step', 'implement')->count(),
                'review' => $last('review')?->verdict,
                'test' => $last('test')?->verdict,
                'security_result' => $last('security')?->verdict,
                'bugs' => $sentBack->count(),
                'findings' => $sentBack->sortByDesc('id')->take(3)->map(fn ($r) => [
                    'step' => $r->step, 'agent' => $r->agent?->name, 'verdict' => $r->verdict, 'findings' => $r->findings ?? [],
                    'at' => $r->finished_at?->toIso8601String(),
                ])->values(),
                'tokens' => (int) round($own->sum(fn ($r) => $r->tokens_in - $r->tokens_cached + $r->tokens_cached * $weight + $r->tokens_out)),
                'seconds' => (int) $own->sum(fn ($r) => $this->seconds($r)),
                'started_at' => $own->first()?->started_at?->toIso8601String(),
                'finished_at' => $state === 'done' ? $own->last()?->finished_at?->toIso8601String() : null,
                'notes' => collect(['dev-notes.md' => 'Dev notes', 'review.md' => 'Review', 'test-report.md' => 'Test report', 'security.md' => 'Security', 'diagnosis.md' => 'Diagnosis'])
                    ->map(fn ($label, $file) => ['label' => $label, 'path' => $request->runDir().'/'.sprintf('s%02d-', $n).$file])
                    ->filter(fn ($f) => is_file($project->memoryPath($f['path'])))->values(),
            ];
        }

        $counts = collect($list)->countBy('state');

        return [
            'request' => [
                'id' => $request->id, 'title' => $request->title, 'type' => $request->type->value, 'status' => $request->status->value,
                'current_step' => $request->current_step, 'created_at' => $request->created_at?->toIso8601String(),
                'hold' => $request->stateValue('hold.text'),
            ],
            'counts' => [
                'total' => count($list), 'done' => $counts->get('done', 0), 'in_progress' => $counts->get('in_progress', 0) + $counts->get('waiting', 0) + $counts->get('paused', 0),
                'todo' => $counts->get('todo', 0), 'bugs' => collect($list)->sum('bugs'),
            ],
            'stories' => $list,
            'choices' => $choices,
        ];
    }

    /** The active request, else the latest one. A request queued behind it does not count yet. */
    private function currentRequest(Project $project): ?WorkRequest
    {
        $requests = fn () => WorkRequest::query()->where('project_id', $project->id)->latest('id');

        return $requests()->whereIn('status', RequestStatus::activeValues())->first()
            ?? $requests()->where('status', '!=', RequestStatus::Waiting)->first();
    }

    private function choice(WorkRequest $r, bool $tickets): array
    {
        return ['id' => $r->id, 'title' => $r->title, 'status' => $r->status->value, 'tickets' => $tickets, 'created_at' => $r->created_at?->toIso8601String()];
    }

    private function seconds(AgentRun $run): int
    {
        if (! $run->started_at || ! $run->finished_at) {
            return 0;
        }

        return max(0, (int) $run->started_at->diffInSeconds($run->finished_at));
    }

    /** One row per day, oldest first; with no range it starts at the first run (at most 90 days back). */
    private function daily(Collection $runs, Collection $sentBack, ?CarbonImmutable $since, string $tz): array
    {
        $today = CarbonImmutable::now($tz)->startOfDay();
        $first = $runs->first()?->created_at?->setTimezone($tz)->startOfDay();
        $start = $since ?? ($first ? CarbonImmutable::instance($first)->max($today->subDays(89)) : $today->subDays(6));

        $day = fn (AgentRun $r) => $r->created_at?->setTimezone($tz)->toDateString();
        $runsByDay = $runs->groupBy($day);
        $backByDay = $sentBack->groupBy($day);

        $rows = [];
        for ($d = $start; $d->lte($today); $d = $d->addDay()) {
            $key = $d->toDateString();
            $list = $runsByDay->get($key, collect());
            $rows[] = [
                'date' => $key,
                'runs' => $list->count(),
                'failed' => $list->where('status', RunStatus::Failed)->count(),
                'sent_back' => $backByDay->get($key, collect())->count(),
                'tokens' => (int) $list->sum(fn ($r) => $r->tokens_in + $r->tokens_out),
            ];
        }

        return $rows;
    }

    /** Outcome of each check step: passed, sent back, failed, stopped. */
    private function checks(Collection $rounds): array
    {
        $labels = ['review' => 'Code review', 'test' => 'Tests', 'security' => 'Security', 'verify' => 'Verify'];

        return collect($labels)->map(function ($label, $step) use ($rounds) {
            $list = $rounds->where('step', $step);

            return [
                'step' => $step,
                'label' => $label,
                'passed' => $list->filter(fn ($r) => $r->status === RunStatus::Succeeded && ! in_array($r->verdict, ReviewFindings::SENT_BACK, true))->count(),
                'sent_back' => $list->filter(fn ($r) => $r->status === RunStatus::Succeeded && in_array($r->verdict, ReviewFindings::SENT_BACK, true))->count(),
                'failed' => $list->where('status', RunStatus::Failed)->count(),
                'stopped' => $list->where('status', RunStatus::Stopped)->count(),
            ];
        })->filter(fn ($c) => $c['passed'] + $c['sent_back'] + $c['failed'] + $c['stopped'] > 0)->values()->all();
    }

    private function byAgent(Collection $runs): array
    {
        return $runs->groupBy('agent_id')->map(fn ($g) => [
            'key' => $g->first()->agent?->key,
            'name' => $g->first()->agent?->name ?? 'Unknown agent',
            'runs' => $g->count(),
            'failed' => $g->where('status', RunStatus::Failed)->count(),
            'tokens' => (int) $g->sum(fn ($r) => $r->tokens_in + $r->tokens_out),
            'seconds' => (int) $g->sum(fn ($r) => $this->seconds($r)),
        ])->sortByDesc('runs')->values()->all();
    }

    private function byEngine(Collection $runs): array
    {
        return $runs->groupBy(fn ($r) => $r->engine ?: 'unknown')->map(fn ($g, $engine) => [
            'engine' => $engine,
            'runs' => $g->count(),
            'tokens' => (int) $g->sum(fn ($r) => $r->tokens_in + $r->tokens_out),
            'cost_usd' => round((float) $g->sum('cost_usd'), 4),
        ])->sortByDesc('runs')->values()->all();
    }

    /** @return list<array{path: string, size: int, updated_at: string, group: string}> */
    private function documents(Project $project): array
    {
        return array_values(array_filter(
            $this->memory->files($project),
            fn ($f) => ! str_starts_with(basename($f['path']), '.') && ! in_array($f['path'], ['config.yaml'], true),
        ));
    }

    private function documentGroups(array $documents): array
    {
        return collect($documents)
            ->groupBy(fn ($f) => array_key_exists($f['group'], self::DOC_GROUPS) ? $f['group'] : 'other')
            ->map(fn ($files, $group) => [
                'group' => $group,
                'label' => self::DOC_GROUPS[$group] ?? 'Other',
                'count' => $files->count(),
                'latest' => $files->sortByDesc('updated_at')->take(5)->map(fn ($f) => [
                    'path' => $f['path'],
                    'name' => $group === 'runs' ? Str::after($f['path'], 'runs/') : basename($f['path']),
                    'size' => $f['size'],
                    'updated_at' => $f['updated_at'],
                ])->values(),
            ])
            ->sortBy(fn ($g) => array_search($g['group'], array_keys(self::DOC_GROUPS), true) === false ? 99 : array_search($g['group'], array_keys(self::DOC_GROUPS), true))
            ->values()->all();
    }
}
