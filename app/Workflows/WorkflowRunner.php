<?php

namespace App\Workflows;

use App\Engines\EngineManager;
use App\Engines\EngineResult;
use App\Engines\EngineTask;
use App\Engines\NoEngineAvailable;
use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RunStatus;
use App\Jobs\ContinueAfterQuota;
use App\Jobs\RunWorkflowStep;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\WorkRequest;
use App\Services\AgentSkills;
use App\Services\AgentPicker;
use App\Services\AgentRunner;
use App\Services\Attachments;
use App\Services\Broadcaster;
use App\Services\DocTemplates;
use App\Services\GitService;
use App\Services\ProjectEnvironment;
use App\Services\ProjectMemory;
use App\Services\StoryPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs any YAML workflow (resources/workflows/*.yaml).
 *
 * Each step: one agent reads its inputs (request, .aiw docs, earlier artifacts, the diff),
 * its final message is saved as the step's handoff file in .aiw/runs/<id>/, then verdicts loop
 * back up the fix ladder (see checkVerdict: never "continue with failing checks") and gates stop for your approval. Per-story steps repeat for
 * every story the BA split out. Only the phases you picked run (work_requests.phases).
 *
 * Ghost never writes git: no branches, commits, resets or pushes. It records where git stood at the
 * start (start_branch, start_head), diffs the working tree against that, checks after every step
 * that the agent did not move HEAD or the branch, and ends with a handoff card of suggestions.
 *
 * Run state lives in work_requests.state: stories, story, loops, flags, awaiting, messages,
 * findings (verdicts whose fix step you left out), suggestions, stopped.
 */
class WorkflowRunner
{
    /** Step names as the chat says them. */
    public const STEP_NAMES = [
        'plan' => 'Plan', 'prd' => 'PRD', 'brief' => 'Brief', 'spec' => 'Spec', 'architecture' => 'Architecture',
        'scaffold' => 'Scaffold', 'implement' => 'Build', 'review' => 'Code review', 'test' => 'Tests',
        'security' => 'Security check', 'docs' => 'Docs', 'index' => 'Indexing', 'answer' => 'Answer',
        'verify' => 'Verify', 'diagnose' => 'Diagnosis', 'refine' => 'Requirement fix', 'reproduce' => 'Reproduce',
    ];

    /** Every build step: keep it small, keep it safe. */
    private const BUILD_RULES = <<<'MD'
        ## Build rules
        - Build only what this asks. Make the smallest change that meets the acceptance criteria and reuse what the project already has. No extra features, layers, abstractions, packages or config "for later".
        - Secure by default: validate every input on the server; check that the user may do the action and reaches only their own data; use the query builder or bound parameters, never SQL built from input; guard mass assignment; escape output (no raw HTML from user data); keep secrets in .env, never in code, logs or responses; hash passwords; rate-limit login and other abuse-prone endpoints.
        MD;

    /** Every code review: block only on what matters, so fix rounds are not spent on taste. */
    private const REVIEW_RULES = <<<'MD'
        ## Review rules
        - VERDICT: CHANGES only for: an unmet acceptance criterion, a bug, a security problem (missing validation or authorization, injection, exposed secrets or private data, unsafe output), or features, layers or dependencies nobody asked for.
        - Put everything else (style, naming, nice-to-haves, refactors) under "Suggestions". Suggestions alone are a PASS.
        MD;

    /** The read-only root-cause step the fix ladder runs when fix rounds keep failing (not in any YAML). */
    private const DIAGNOSE_TASK = <<<'MD'
        The checks on this work keep failing after several fix rounds. Find the real cause; do not fix it yourself.
        Review both the code and the requirement: read the story (or spec), the developer's notes, what the check reported (below), the diff and the current code.
        Run read-only commands when they help (for example, run the failing test and read its output). Do not edit files.
        Say what the root cause is and exactly how to fix it, and who should: which files and functions, or which part of the requirement.
        End with exactly one of these lines:
        CAUSE: CODE (the code must change to meet the story)
        CAUSE: TEST (the code meets the story; the check or its test is wrong)
        CAUSE: REQUIREMENT (the story or spec is unclear, contradicts itself or the architecture, or cannot be built as written)
        CAUSE: ENVIRONMENT (something outside the code: a service that is not running, a missing credential or tool). For ENVIRONMENT, say exactly what the user must do.
        MD;

    /** Steps whose output is the spec later steps work from. */
    private const SPEC_FILES = ['tech-spec.md', 'brief.md', 'plan.md', 'prd.md'];

    private const HANDOFF_HEADINGS = ['branch' => 'Branch', 'commit' => 'Commit message', 'pr_title' => 'PR title', 'pr_body' => 'PR body'];


    public function __construct(
        private AgentRunner $runner,
        private Broadcaster $broadcaster,
        private ProjectMemory $memory,
        private GitService $git,
        private ProjectEnvironment $environment,
        private DocTemplates $templates,
    ) {}

    public function definition(WorkRequest $request): WorkflowDefinition
    {
        return WorkflowDefinition::load($request->workflow ?: $request->type->workflow(), $request->project->path);
    }

    public function start(WorkRequest $request): void
    {
        $definition = $this->definition($request);
        $path = $request->project->path;
        $this->memory->hideFromGit($request->project);

        // Read-only facts: where git stood when the run started. Ghost never branches or commits.
        if ($this->git->isRepo($path)) {
            $request->forceFill(['start_branch' => $this->git->currentBranch($path), 'start_head' => $this->git->head($path)])->save();
        }

        $phases = $request->phases === null ? 'all' : implode(', ', $request->phases);
        $this->memory->writeRunFile($request, 'request.md', $request->title, "- Type: {$request->type->label()}\n- Workflow: {$definition->name}\n- Phases: {$phases}\n- Started on: ".($request->start_branch ?: 'no branch').($request->start_head ? ' @ '.substr($request->start_head, 0, 7) : '')."\n\n{$request->body}");
        $request->putState(['stories' => [], 'story' => 0, 'loops' => [], 'messages' => [], 'flags' => [], 'findings' => [], 'stopped' => false,
            // Files already dirty or untracked before the run: yours, not the run's (see GitService::changesSince).
            'baseline' => $this->git->fingerprint($path)]);

        $first = $definition->first()['id'];
        $this->setState($request, RequestStatus::Queued, $first);
        if ($this->askDesign($request, $first)) {
            return;
        }
        $this->dispatchStep($request, $first);
    }

    /**
     * New projects only: which saved UI design to build with, or let the agents design it.
     * Not asked when there are no UI templates, when the project already chose, or when the request names one.
     */
    private function askDesign(WorkRequest $request, string $first): bool
    {
        $project = $request->project;
        if (($request->workflow ?: $request->type->workflow()) !== 'new_project' || $project->ui_template !== null || ! $request->gateEnabled('design')) {
            return false;
        }
        if ($named = $this->templates->namedDesign($request)) {
            $project->forceFill(['ui_template' => $named->code])->save();

            return false;
        }
        $options = $this->templates->designOptions($project);
        if ($options === []) {
            return false;
        }
        $this->ask($request, 'design', 'Choose a UI design', 'Pick one of your saved UI templates for this project, or let the agents design it.', null, ['step' => $first], ['options' => $options]);

        return true;
    }

    /** Start a request you queued behind another one ("Queue as new request"). */
    public function startWaiting(WorkRequest $request): void
    {
        $request->forceFill(['status' => RequestStatus::Queued])->save();
        $this->start($request);
    }

    public function runStep(WorkRequest $request, string $stepId, ?string $feedback = null): void
    {
        $request->refresh();
        if (! $request->status->isActive() || $request->stateValue('stopped')) {
            return;
        }

        if ($request->pause_requested) {
            $request->forceFill(['pause_requested' => false, 'pending_step' => $stepId, 'pending_feedback' => $feedback])->save();
            $this->setState($request, RequestStatus::Paused, $stepId);

            return;
        }

        $definition = $this->definition($request);
        $step = $this->stepFor($request, $definition, $stepId);

        if (! in_array($stepId, ['diagnose', 'refine'], true) && ! $this->shouldRun($request, $step)) {
            $this->advance($request, $definition, $stepId);

            return;
        }

        if ($request->budget_tokens && $request->tokensUsed() >= $request->budget_tokens) {
            $this->ask($request, 'budget', 'Token budget reached', 'This run used '.number_format($request->tokensUsed())." of its {$request->budget_tokens} token budget (cached re-reads count at ".(int) round(config('ghost.cached_token_weight', 0.1) * 100)."%). Approve to raise the budget by half and continue with the {$stepId} step.", null, ['step' => $stepId, 'feedback' => $feedback]);

            return;
        }

        $this->setState($request, RequestStatus::Running, $stepId);

        $agent = $this->agentFor($request, $step);
        $story = ! empty($step['per_story']) ? $this->currentStory($request) : [];
        $loopKey = $this->loopKey($step['id'], $story);
        $attempt = (int) $request->stateValue("loops.$loopKey", 0);

        $messages = $request->stateValue('messages', []);
        // What this step was asked (its review feedback included), so Continue can ask it again after a failure.
        $request->putState(['messages' => [], 'last_step' => ['id' => $stepId, 'story' => $story['n'] ?? null, 'feedback' => $feedback]]);

        $step['agent_key'] = $agent->key; // templates apply by the agent that really runs (AgentPicker)
        $step['images'] = $this->templates->imagesFor($request, $step);
        $prompt = $this->prompt($request, $step, $story, $feedback, $messages);
        // The first fix round may continue the developer's session; later rounds want a fresh look.
        $previous = $attempt === 1 && $feedback && $step['agent'] === 'developer' && ($step['mode'] ?? 'read') === 'edit'
            ? $request->runs()->where('step', $step['id'])->when(isset($story['n']), fn ($q) => $q->where('story', $story['n']))->latest('id')->first()
            : null;
        $before = $this->gitState($request);
        $edits = ($step['mode'] ?? 'read') !== 'read';
        $files = $edits ? $this->git->fingerprint($request->project->path) : null;
        if ($edits && $files !== null && isset($story['n']) && ! empty($step['per_story']) && $request->stateValue('story_base.n') !== $story['n']) {
            // The working tree as this story starts: review and test then see only this story's changes.
            $request->putState(['story_base' => ['n' => $story['n'], 'files' => $files]]);
        }
        try {
            $run = $this->runner->run($request, $agent, $step, $prompt, $story, $attempt, $previous);
        } catch (NoEngineAvailable $e) {
            // No engine can take the step (all out of quota, or none enabled): wait, never fail.
            $this->holdForEngines($request, $stepId, $feedback, $story, $e->getMessage());

            return;
        }
        $moved = $this->guard($request, $run, $before);
        if ($edits && $files !== null && ($after = $this->git->fingerprint($request->project->path)) !== null) {
            // Whether this round touched any file (.aiw/ notes do not count): see checkVerdict.
            $request->putState(["changed.$loopKey" => $after !== $files]);
        }

        $request->refresh();
        if ($run->status === RunStatus::Stopped) {
            // Switch engine restarts the step; Stop leaves the request stopped.
            if ($request->stateValue('restart') && $request->status->isActive() && ! $request->stateValue('stopped')) {
                $request->putState(['restart' => false]);
                $this->dispatchStep($request, $stepId, $feedback);
            }

            return;
        }
        if (! $request->status->isActive() || $request->stateValue('stopped')) {
            return;
        }
        if ($run->status !== RunStatus::Succeeded) {
            $this->recover($request, $agent, $stepId, $feedback, $story, $run, $moved);

            return;
        }

        $this->handleOutput($request, $step, $story, $run);

        // The agent moved HEAD or the branch: stop here and let you look. Ghost never reverts it.
        if ($moved) {
            $this->ask($request, 'guard', 'Agent changed git state', "$moved\n\nGhost did not undo anything. Check `git log` and `git branch`, fix it your way, then approve to continue the run or reject to stop it.", $run, ['step' => $stepId]);

            return;
        }

        $this->afterStep($request, $definition, $step, $story, $run);
    }

    /** Verdict loops, then the step's gate, then the next step. */
    private function afterStep(WorkRequest $request, WorkflowDefinition $definition, array $step, array $story, AgentRun $run): void
    {
        if ($step['id'] === 'diagnose') {
            $this->afterDiagnosis($request, $definition, $story, $run);

            return;
        }
        if ($step['id'] === 'refine') {
            $this->afterRefine($request, $definition, $story, $run);

            return;
        }
        if ($step['id'] === 'setup') {
            $this->connectEnvironment($request, $run);
        }
        if ($this->tooManyContainers($request, $step, $story, $run)) {
            return;
        }
        if ($this->checkVerdict($request, $definition, $step, $story, $run)) {
            return;
        }

        if (($gate = $step['gate'] ?? null) && $request->gateEnabled($gate)) {
            // You start the project's Docker stack and confirm its database; Ghost never runs Docker.
            $payload = $gate === 'environment'
                ? $this->environment->suggest($request->project, (string) $run->output) + ['commit' => (bool) $request->suggest_git]
                : null;
            $note = ! empty($step['split_stories']) ? app(StoryPlanner::class)->note($request) : '';
            $this->ask($request, $gate, $this->gateTitle($gate, $step), $note.(string) $run->output, $run, ['step' => $step['id']], $payload);

            return;
        }

        $this->advance($request, $definition, $step['id']);
    }

    /**
     * @param  array  $data  extra answers from the card: for the environment gate, `connection`
     *                       (checked before anything is decided) and `commit` (whether you will commit)
     */
    public function decide(Approval $approval, bool $approved, ?string $feedback = null, array $data = []): void
    {
        if ($approval->kind === 'environment') {
            $this->environmentAnswer($approval, $approved, $data);
        }
        if ($approval->kind === 'design') {
            $this->designAnswer($approval, $data);
        }

        $approval->update([
            'status' => $approved ? ApprovalStatus::Approved : ApprovalStatus::Rejected,
            'feedback' => $feedback,
            'decided_at' => now(),
        ]);
        $this->broadcaster->approval($approval);

        $request = $approval->workRequest()->with('project')->first();
        $awaiting = $request->stateValue('awaiting', []);
        $request->putState(['awaiting' => null]);
        $step = $awaiting['step'] ?? null;
        $definition = $this->definition($request);

        switch ($approval->kind) {
            case 'final':
            case 'handoff':
                if ($approved) {
                    $this->complete($request, RequestStatus::Completed);
                } elseif (filled($feedback) && ($retry = $this->lastEditStep($request, $definition))) {
                    $this->continueWith($request, $retry, "You reviewed the result and asked for changes:\n$feedback");
                } else {
                    $this->complete($request, RequestStatus::Rejected);
                }
                break;

            case 'budget':
                if ($approved) {
                    $request->forceFill(['budget_tokens' => (int) ceil(max($request->budget_tokens, 1) * 1.5)])->save();
                    $this->continueWith($request, $step, $awaiting['feedback'] ?? null);
                } else {
                    $this->complete($request, RequestStatus::Stopped);
                }
                break;

            case 'guard':
                if ($approved && $step && ($run = $approval->run)) {
                    $stepDef = $this->stepFor($request, $definition, $step);
                    $story = ! empty($stepDef['per_story']) ? $this->currentStory($request) : [];
                    $this->setState($request, RequestStatus::Running, $step);
                    $this->afterStep($request, $definition, $stepDef, $story, $run);
                } else {
                    $request->forceFill(['summary' => 'Stopped after the agent changed git state.'])->save();
                    $this->complete($request, RequestStatus::Stopped);
                }
                break;

            case 'loop':
            case 'review':
                // Approve = send the findings back to the developer. Reject = continue without fixing
                // (or fix your way, when you wrote feedback). Ghost no longer asks `loop`: kept for older cards.
                if ($approved) {
                    $request->putState(['loops.'.$awaiting['loop_key'] => 0]);
                    $this->continueWith($request, $awaiting['retry'], $awaiting['findings'] ?? null);
                } elseif (filled($feedback)) {
                    $this->continueWith($request, $awaiting['retry'], "Your feedback:\n$feedback");
                } else {
                    $this->advance($request, $definition, $step);
                }
                break;

            case 'design':
                // Either answer starts the run: with the chosen template, or with the agents designing it.
                $this->dispatchStep($request, $step);
                break;

            case 'environment':
                // Approve = connected (checked above). Reject with feedback = DevOps fixes the setup.
                // Reject without feedback = skip for now: the run goes on without a database.
                if ($approved || blank($feedback)) {
                    $this->advance($request, $definition, $step);
                } else {
                    $this->continueWith($request, $step, "The user could not start the environment you scaffolded:\n$feedback");
                }
                break;

            default: // step gates: plan, architecture, memory
                if ($approved) {
                    $this->advance($request, $definition, $step);
                } elseif (filled($feedback)) {
                    $this->continueWith($request, $step, "You rejected the previous version with this feedback:\n$feedback");
                } else {
                    $this->complete($request, RequestStatus::Rejected);
                }
        }
    }

    /** Saves the chosen UI template on the project; anything else (or no answer) means the agents design it. */
    private function designAnswer(Approval $approval, array $data): void
    {
        $project = $approval->workRequest->project;
        $code = $data['ui_template'] ?? 'auto';
        $template = $code === 'auto' ? null : $this->templates->design($project, (string) $code);
        if ($code !== 'auto' && ! $template) {
            throw ValidationException::withMessages(['ui_template' => 'That UI template no longer exists. Pick another one.']);
        }
        $project->forceFill(['ui_template' => $template?->code ?? 'auto'])->save();
        $approval->forceFill(['payload' => [...(array) $approval->payload, 'chosen' => $template?->code ?? 'auto']])->save();
    }

    /** Saves your git answer, and on approve checks then saves the connection. Nothing is decided on a failed check. */
    private function environmentAnswer(Approval $approval, bool $approved, array $data): void
    {
        $request = $approval->workRequest;
        if ($approved) {
            $connection = $data['connection'] ?? null;
            if (! is_array($connection)) {
                throw ValidationException::withMessages(['connection' => 'Enter the database connection, or skip for now.']);
            }
            $check = $this->environment->check($connection);
            if (! $check['ok']) {
                throw ValidationException::withMessages(['connection' => $check['message']]);
            }
            $this->environment->save($request->project, $connection);
        }
        if (array_key_exists('commit', $data) && $data['commit'] !== null) {
            $request->forceFill(['suggest_git' => (bool) $data['commit']])->save();
            $request->project->forceFill(['suggest_git' => (bool) $data['commit']])->save();
        }
    }

    // Controls -------------------------------------------------------------

    public function pause(WorkRequest $request): void
    {
        $request->forceFill(['pause_requested' => true])->save();
        $this->broadcaster->request($request);
    }

    public function resume(WorkRequest $request): void
    {
        if ($request->status === RequestStatus::Paused) {
            $step = $request->pending_step;
            $feedback = $request->pending_feedback;
            if ($key = $request->stateValue('hold.reset_loop')) {
                // "continue" after the fix ladder ran out (or after you fixed the environment): fresh rounds.
                $request->putState(["loops.$key" => 0, "diagnosis.$key" => null, "escalate.$key" => null]);
            }
            $request->putState(['hold' => null]);
            $request->forceFill(['pause_requested' => false, 'pending_step' => null, 'pending_feedback' => null, 'summary' => null])->save();
            $this->continueWith($request, $step, $feedback);

            return;
        }
        $request->forceFill(['pause_requested' => false])->save();
        $this->broadcaster->request($request);
    }

    /**
     * A step that did not succeed never ends the run. Out of quota: wait for the reset and continue by
     * itself. Any other error: try the step once more, then pause and say why; "continue" picks it up.
     */
    private function recover(WorkRequest $request, Agent $agent, string $stepId, ?string $feedback, array $story, AgentRun $run, ?string $moved): void
    {
        $output = trim((string) $run->output);
        if (EngineResult::isLimitMessage($output) && app(EngineManager::class)->nextQuotaReset()) {
            $this->holdForEngines($request, $stepId, $feedback, $story, $output);

            return;
        }

        $key = 'retries.'.$this->loopKey($stepId, $story);
        if (! $moved && (int) $request->stateValue($key, 0) < 1) {
            $request->putState([$key => (int) $request->stateValue($key, 0) + 1]);
            $this->event($run, 'status', ['text' => "{$agent->name} hit an error. Ghost is trying this step once more."]);
            $this->dispatchStep($request, $stepId, $feedback);

            return;
        }

        $this->hold($request, $stepId, $feedback, 'error',
            "{$agent->name} hit an error on ".$this->where($stepId, $story).': '.Str::limit(Str::squish($output), 300)
            .($moved ? "\n\n$moved" : '')
            ."\n\nI paused the run there. Say “continue” to try again, or tell me what to change first.");
    }

    /** Every engine that could take the step is out of quota (or none is enabled): wait for the soonest reset. */
    private function holdForEngines(WorkRequest $request, string $stepId, ?string $feedback, array $story, string $reason): void
    {
        $engines = app(EngineManager::class);
        $until = $engines->nextQuotaReset();
        if (! $until) {
            $this->hold($request, $stepId, $feedback, 'error', 'No engine can run '.$this->where($stepId, $story).': '.Str::limit($reason, 300)
                ."\n\nI paused the run there. Turn an engine on in Settings, then say “continue”.");

            return;
        }
        $at = $until->setTimezone(config('ghost.timezone', 'UTC'))->format('M j, g:i A');
        $this->hold($request, $stepId, $feedback, 'quota',
            "Paused at ".$this->where($stepId, $story).': out of quota ('.$engines->quotaText().").\n\nI'll continue by myself at $at. Say “continue” to try sooner, or “stop” to end the run.",
            $until);
    }

    /** Called when a step's job crashed outside the agent run: pause, never fail. */
    public function holdAfterCrash(WorkRequest $request, string $stepId, ?string $feedback, Throwable $e): void
    {
        $request->refresh();
        if (! $request->status->isActive() || $request->stateValue('stopped')) {
            return;
        }
        $definition = $this->definition($request);
        $step = $this->stepFor($request, $definition, $stepId);
        $story = ! empty($step['per_story']) ? $this->currentStory($request) : [];
        // The crash cut the step's run short: it will never finish, so it must not show as running.
        foreach ($request->runs()->where('step', $stepId)->where('status', RunStatus::Running)->get() as $run) {
            $run->fill(['status' => RunStatus::Failed, 'output' => Str::limit('Ghost hit an error: '.$e->getMessage(), 2000), 'finished_at' => now()])->save();
            $this->broadcaster->run($run);
        }
        // Only a quota problem waits for a reset. Another engine being out of quota does not explain this crash.
        if (($e instanceof NoEngineAvailable || EngineResult::isLimitMessage($e->getMessage())) && app(EngineManager::class)->nextQuotaReset()) {
            $this->holdForEngines($request, $stepId, $feedback, $story, $e->getMessage());

            return;
        }
        $this->hold($request, $stepId, $feedback, 'error', 'Ghost hit an error on '.$this->where($stepId, $story).': '.Str::limit($e->getMessage(), 300)
            ."\n\nI paused the run there. Say “continue” to try again.");
    }

    /** Pause with a reason you can read in the chat; `until` schedules continuing by itself. */
    /** @param  string  $why  quota | error | stuck (fix ladder ran out) | needs_you (a cause outside the code) */
    private function hold(WorkRequest $request, string $stepId, ?string $feedback, string $why, string $text, ?CarbonImmutable $until = null, array $extra = []): void
    {
        $request->putState(['hold' => ['why' => $why, 'text' => $text, 'step' => $stepId, 'until' => $until?->toIso8601String(), 'at' => now()->toIso8601String()] + $extra]);
        $request->forceFill([
            'status' => RequestStatus::Paused, 'pause_requested' => false,
            'pending_step' => $stepId, 'pending_feedback' => $feedback, 'summary' => $text,
        ])->save();
        $this->broadcaster->request($request);
        // A sync queue (tests) would run the delayed job at once: only a real queue can wait for the reset.
        if ($until && config('queue.default') !== 'sync') {
            ContinueAfterQuota::dispatch($request->id)->delay($until->addMinute());
        }
    }

    /** "Build · story 8 of 12" */
    public function where(string $stepId, array $story = [], ?WorkRequest $request = null): string
    {
        $label = self::STEP_NAMES[$stepId] ?? Str::headline($stepId);
        if (isset($story['n'])) {
            $count = $request ? count($request->stateValue('stories', [])) : null;
            $label .= ' · story '.$story['n'].($count ? " of $count" : '');
        }

        return $label;
    }

    /** Failed or stopped (and not finished), with a step to pick up at; paused runs continue with Resume. */
    public static function canContinue(WorkRequest $request): bool
    {
        return in_array($request->status, [RequestStatus::Failed, RequestStatus::Stopped, RequestStatus::Paused], true)
            && (bool) ($request->current_step ?: $request->pending_step);
    }

    /**
     * Continue a failed or stopped run where it ended: same step, same story, same review feedback.
     * A step whose last run finished (the run ended at its gate or verdict) is not run again.
     */
    public function continueRun(WorkRequest $request): void
    {
        if ($request->status === RequestStatus::Paused) {
            $this->resume($request);

            return;
        }
        if (! self::canContinue($request)) {
            throw ValidationException::withMessages(['request' => 'This run has nothing to continue.']);
        }

        $stepId = $request->current_step;
        $definition = $this->definition($request);
        $step = $this->stepFor($request, $definition, $stepId);
        $story = ! empty($step['per_story']) ? $this->currentStory($request) : [];

        $request->putState(['stopped' => false, 'restart' => false]);
        $request->forceFill(['pause_requested' => false, 'pending_step' => null, 'pending_feedback' => null, 'summary' => null])->save();

        $last = $request->runs()->where('step', $stepId)->when(isset($story['n']), fn ($q) => $q->where('story', $story['n']))->latest('id')->first();
        if ($last && $last->status === RunStatus::Succeeded && $this->stepFinishedLast($request, $last)) {
            $this->setState($request, RequestStatus::Running, $stepId);
            $this->afterStep($request, $definition, $step, $story, $last);

            return;
        }

        $saved = $request->stateValue('last_step');
        $feedback = ($saved['id'] ?? null) === $stepId && ($saved['story'] ?? null) === ($story['n'] ?? null)
            ? ($saved['feedback'] ?? null)
            : $this->feedbackFrom($last);

        $this->continueWith($request, $stepId, $feedback);
    }

    /** True when $run is the newest run of the request (nothing ran after it). */
    private function stepFinishedLast(WorkRequest $request, AgentRun $run): bool
    {
        return (int) $request->runs()->max('id') === $run->id;
    }

    /** The "Fix this first" section a failed run was given (runs from before Continue saved it). */
    private function feedbackFrom(?AgentRun $run): ?string
    {
        if (! $run || ! preg_match('/^## Fix this first\R(.*?)(?=^## Messages from the user\R|^_This is a read-only step|^_Work in the current folder|\z)/ms', (string) $run->prompt, $m)) {
            return null;
        }

        return trim($m[1]) ?: null;
    }

    /**
     * Stop for real: the running CLI and its children get Ctrl+C, then SIGTERM, then SIGKILL (CliEngine),
     * and the stopped flag keeps every later dispatch (next step, verdict retry, engine restart) from
     * starting. Files stay as they are on disk; Ghost runs no git to clean up.
     */
    public function stop(WorkRequest $request): void
    {
        $request->putState(['stopped' => true, 'restart' => false]);
        foreach ($request->runs()->where('status', RunStatus::Running)->pluck('id') as $runId) {
            Cache::put(EngineTask::stopKey($runId), true, now()->addHour());
        }
        $request->runs()->where('status', RunStatus::Queued)->update(['status' => RunStatus::Stopped, 'finished_at' => now()]);
        $request->approvals()->where('status', ApprovalStatus::Pending)->update(['status' => ApprovalStatus::Rejected, 'decided_at' => now(), 'feedback' => 'Run stopped']);
        $this->complete($request, RequestStatus::Stopped);
    }

    /** Your message reaches the agent at its next step (or the restarted step when paused). */
    public function message(WorkRequest $request, string $text): void
    {
        $messages = $request->stateValue('messages', []);
        $messages[] = $text;
        $request->putState(['messages' => $messages]);
        $this->broadcaster->request($request);
    }

    /** Pin an engine for the rest of the run (null = back to auto). Restarts the running step on it. */
    public function switchEngine(WorkRequest $request, ?string $engine, bool $restart = true): void
    {
        $overrides = $request->overrides ?? [];
        $overrides['engine'] = $engine;
        $request->forceFill(['overrides' => $overrides])->save();

        $running = $request->runs()->where('status', RunStatus::Running)->pluck('id');
        if ($restart && $running->isNotEmpty()) {
            $request->putState(['restart' => true]);
            foreach ($running as $runId) {
                Cache::put(EngineTask::stopKey($runId), true, now()->addHour());
            }
        }
        $this->broadcaster->request($request);
    }

    // Steps ----------------------------------------------------------------

    /** A workflow step, or the fix ladder's diagnosis step built for the check that keeps failing. */
    private function stepFor(WorkRequest $request, WorkflowDefinition $definition, string $stepId): array
    {
        if ($stepId === 'refine') {
            $ctx = (array) $request->stateValue('refining', []);
            $owner = $definition->step($ctx['owner'] ?? $definition->first()['id']);

            return [
                'id' => 'refine',
                'agent' => $owner['agent'],
                'mode' => 'read',
                'per_story' => (bool) ($ctx['per_story'] ?? false),
                'reads' => array_values(array_filter([($ctx['per_story'] ?? false) ? 'story' : ($ctx['file'] ?? null), 'architecture', 'project-context'])),
                'task' => "You wrote this requirement. The Architect found that it is why the checks keep failing:\n\n".($ctx['diagnosis'] ?? '')."\n\n"
                    .(($ctx['per_story'] ?? false)
                        ? 'Rewrite this story so it is clear, consistent and can be built: keep its intent and scope, fix only what the diagnosis found. '
                          .'Reply with the whole corrected story only, starting with its "## Story N: <title>" heading, with Given/When/Then acceptance criteria and "Security: yes|no".'
                        : 'Rewrite the spec so it is clear, consistent and can be built: keep its intent and scope, fix only what the diagnosis found. Reply with the whole corrected spec only.'),
            ];
        }
        if ($stepId !== 'diagnose') {
            return $definition->step($stepId);
        }
        $ctx = (array) $request->stateValue('diagnosing', []);
        $retry = $definition->step($ctx['retry'] ?? 'implement');
        $check = isset($ctx['check']) ? $definition->step($ctx['check']) : [];
        $reads = ['story', ...($retry['reads'] ?? []), $retry['writes'] ?? null, $check['writes'] ?? null, 'diff'];

        return [
            'id' => 'diagnose',
            'agent' => 'architect',
            'mode' => 'read',
            'tier' => 'deep',
            'per_story' => ! empty($retry['per_story']),
            'other_vendor_than' => $retry['id'],
            'reads' => array_values(array_unique(array_filter($reads, fn ($r) => is_string($r) && $r !== 'adr' && $r !== 'architecture'))),
            'writes' => 'diagnosis.md',
            'task' => self::DIAGNOSE_TASK."\n\n## What the ".($ctx['checker'] ?? 'check')." reported\n".($ctx['findings'] ?? ''),
        ];
    }

    private function shouldRun(WorkRequest $request, array $step): bool
    {
        if (! $request->runsPhase($step['id'])) {
            return false;
        }

        return match ($step['when'] ?? null) {
            null => true,
            'security_sensitive' => (bool) $request->stateValue('flags.security') || $this->sensitiveWithoutPlan($request),
            'story_security' => (bool) ($this->currentStory($request)['security'] ?? $request->stateValue('flags.security')) || $this->sensitiveWithoutPlan($request),
            default => true,
        };
    }

    /** You skipped the step that marks a change as security-sensitive: then the request's own words do. */
    private function sensitiveWithoutPlan(WorkRequest $request): bool
    {
        return $request->phases !== null
            && array_intersect(['spec', 'reproduce', 'brief', 'prd'], $request->phases) === []
            && AgentPicker::sensitive($request->title.' '.$request->body);
    }

    private function agentFor(WorkRequest $request, array $step): Agent
    {
        $key = $step['agent'];
        if ($key === 'developer') {
            // Only a real story has words of its own; without stories the request is the story.
            $story = ! empty($step['per_story']) && $request->stateValue('stories', []) !== [] ? $this->currentStory($request) : [];
            // A run option with one developer gives them every build step, except work that is DevOps', QA's or the Tech Writer's.
            $key = AgentPicker::builder($request, (string) ($story['title'] ?? ''), StoryPlanner::onlyDeveloper($request->overrides['developers'] ?? null));
        } elseif ($request->type === RequestType::Question && $key === 'architect') {
            $key = AgentPicker::answerer((string) $request->body);
        }

        return Agent::byKey($key);
    }

    private function currentStory(WorkRequest $request): array
    {
        $stories = $request->stateValue('stories', []);
        if ($stories === []) {
            return ['n' => 1, 'title' => $request->title, 'file' => null, 'security' => (bool) $request->stateValue('flags.security')];
        }

        return $stories[min((int) $request->stateValue('story', 0), count($stories) - 1)];
    }

    private function loopKey(string $stepId, array $story): string
    {
        return $stepId.(isset($story['n']) ? '_s'.$story['n'] : '');
    }

    private function prompt(WorkRequest $request, array $step, array $story, ?string $feedback, array $messages): string
    {
        $project = $request->project;
        $parts = ["# Task\n".trim($step['task'])];
        $noSpec = false;

        foreach ($step['reads'] ?? [] as $read) {
            if (in_array($read, self::SPEC_FILES, true) && $this->memory->readRunFile($request, $read) === '') {
                $noSpec = true; // the step that writes it was skipped (or has not run)
            }
            $text = match (true) {
                $read === 'request' => "## Request\n**{$request->title}**\n\n{$request->body}",
                $read === 'diff' => $this->diffSection($request, ! empty($step['per_story']) ? $story : []),
                $read === 'story' => $story ? '## Story '.$story['n'].(count($story['parts'] ?? []) > 1 ? ' (PRD stories '.implode(', ', $story['parts']).')' : '').": {$story['title']}\n".($story['file'] ? $this->memory->readRunFile($request, $story['file']) : $request->body) : '',
                $read === 'stories' => $this->storiesSection($request),
                str_ends_with($read, '.md') => ($c = $this->runFileFor($request, $read, $story)) !== '' ? "## $read (from earlier step)\n".Str::limit($c, 12000) : '',
                default => ($c = $this->memory->read($project, $read)) !== '' ? "## .aiw/$read\n$c" : '',
            };
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        if ($request->type !== RequestType::Onboarding && ! in_array('request', $step['reads'] ?? [], true)) {
            $parts[] = $noSpec
                ? "## Request (no spec was written in this run: treat this as the spec)\n**{$request->title}**\n\n{$request->body}"
                : "## Original request\n{$request->title}";
        }
        if (($step['gate'] ?? null) === 'environment' || $step['id'] === 'setup') {
            $docker = AgentRunner::dockerEnv(Agent::byKey($step['agent_key'] ?? $step['agent']), $step['mode'] ?? 'read') !== [];
            $parts[] = "## Ports\nGhost already uses these host ports: ".implode(', ', ProjectEnvironment::reservedPorts())
                .'. Publish the app and the database on other host ports (e.g. 8090 and 33061), set through .env so the user can change them. '
                .($docker
                    ? 'You can run Docker: start the stack and run the migrations yourself. Still end with "## Start the environment" and one code block of the exact commands, so the user can start it again later.'
                    : 'Ghost does not run Docker: end with "## Start the environment" and one code block of the exact commands the user runs (start the stack, run migrations).');
        }
        if ($request->type === RequestType::NewProject && ($max = (int) config('ghost.max_containers')) > 0
            && ($step['id'] === 'architecture' || ($step['mode'] ?? 'read') !== 'read')) {
            $parts[] = self::containersSection($max);
        }
        if (($env = $this->environment->promptSection($project)) !== '' && ($step['mode'] ?? 'read') !== 'read') {
            $parts[] = $env;
        }
        if (! empty($request->overrides['quick']) && $step['agent'] === 'qa' && ($step['mode'] ?? 'read') === 'tests') {
            $parts[] = "## Quick fix\nNo separate code review runs in this quick fix, so you are the only check. Besides running the checks, read the diff and fail on clear bugs against the request.";
        }
        if ($step['agent'] === 'writer' && ! $request->suggest_git) {
            $parts[] = '_The user will not commit this through Ghost: leave out the Branch, Commit message, PR title and PR body sections._';
        }
        if (($templates = $this->templates->promptSection($request, $step)) !== '') {
            $parts[] = $templates;
        }
        // Skills only when this request needs them: its words decide, with the story and your notes.
        $about = implode("\n", array_filter([$request->title, $request->body, $story['title'] ?? null, $feedback, ...$messages]));
        if (($skills = app(AgentSkills::class)->promptSection($request, $step['agent_key'] ?? $step['agent'], $about)) !== '') {
            $parts[] = $skills;
        }
        if (($files = app(Attachments::class)->promptSection($project, $request->attachments ?? [])) !== '') {
            $parts[] = $files;
        }
        if ($step['agent'] === 'developer' && ($step['mode'] ?? 'read') === 'edit') {
            $parts[] = self::BUILD_RULES;
        }
        if ($step['agent'] === 'reviewer') {
            $parts[] = self::REVIEW_RULES;
        }
        if ($feedback) {
            $parts[] = "## Fix this first\n$feedback";
        }
        if ($messages) {
            $parts[] = "## Messages from the user\n".implode("\n\n", $messages);
        }
        if (($step['mode'] ?? 'read') === 'read') {
            $parts[] = '_This is a read-only step. Do not edit files._';
        } else {
            $parts[] = '_Work in the current folder. Never run git commands that change history or branches (commit, checkout, switch, branch, merge, rebase, reset, push, tag, stash). The user handles git. Finish with a short summary of what you changed._';
        }

        return implode("\n\n", $parts);
    }

    /** A handoff file, preferring this story's own copy (per-story steps write s01-dev-notes.md and so on). */
    private function runFileFor(WorkRequest $request, string $file, array $story): string
    {
        if (isset($story['n']) && ($own = $this->memory->readRunFile($request, sprintf('s%02d-', $story['n']).$file)) !== '') {
            return $own;
        }

        return $this->memory->readRunFile($request, $file);
    }

    /**
     * Working tree (uncommitted work plus anything committed since) against diff_base, else start_head.
     * For a per-story step, only the files this story changed (since its first edit step started).
     */
    private function diffSection(WorkRequest $request, array $story = []): string
    {
        $path = $request->project->path;
        if (! $this->git->isRepo($path)) {
            return '';
        }
        $base = $request->diffBase();
        $label = $this->baseLabel($request);
        $only = $this->storyPaths($request, $story);
        $perStory = $only !== null;
        $scope = '';
        if ($perStory) {
            $label .= ", story {$story['n']} only";
            $earlier = count(array_diff($this->runPaths($request) ?? [], $only));
            $scope = $earlier ? "\n\nOnly the files changed for this story are shown. $earlier other file(s) changed earlier in this run are left out: open them if this story depends on them." : '';
        } else {
            $only = $this->runPaths($request);
        }
        $stat = $this->git->diffStat($path, $base, $only);
        $diff = $this->git->diff($path, $base, 60000, $only);

        $noCommits = $this->git->head($path) === null
            ? "\n\nThe repository has no commits yet, so every file shows as untracked (??). That is expected here; it does not mean the work is missing."
            : '';

        if ($diff === '') {
            // Not "nothing to review": the work may already be in the code (an earlier run, or the user).
            $status = $this->git->statusSummary($path);

            return "## Diff against $label\n".($perStory ? 'This story has not changed any files yet.' : 'This run has not changed any files yet.')."\n\n"
                .'An empty diff is not a finding. The work may already be in the code, from an earlier run or from the user: review the current files for the request.'
                .$noCommits
                .($status !== '' ? "\n\n## Working tree (uncommitted)\n```\n$status\n```" : '');
        }

        return "## Diff against $label$noCommits$scope\n```\n$stat\n```\n\n```diff\n$diff\n```";
    }

    /**
     * Files this story changed since its snapshot, or null when there is none (no per-story step,
     * a base you typed, or a run that started before story snapshots existed).
     */
    private function storyPaths(WorkRequest $request, array $story): ?array
    {
        $base = $request->stateValue('story_base');
        if (! isset($story['n']) || $request->diff_base || ! is_array($base) || ($base['n'] ?? null) !== $story['n'] || ! is_array($base['files'] ?? null)) {
            return null;
        }

        return array_values(array_column(array_filter($this->git->changesSince($request->project->path, $base['files']), fn ($c) => ! in_array($c['kind'], ['reverted', 'removed'], true)), 'path'));
    }

    private function baseLabel(WorkRequest $request): string
    {
        if ($request->diff_base) {
            return $request->diff_base;
        }

        return $request->start_head
            ? ($request->start_branch ?: 'HEAD').' @ '.substr($request->start_head, 0, 7).' (where the run started)'
            : 'HEAD';
    }

    private function storiesSection(WorkRequest $request): string
    {
        $stories = $request->stateValue('stories', []);

        return $stories ? "## Stories\n".collect($stories)->map(fn ($s) => "- Story {$s['n']}: {$s['title']} (.aiw/{$request->runDir()}/{$s['file']})")->implode("\n") : '';
    }

    private function handleOutput(WorkRequest $request, array $step, array $story, AgentRun $run): void
    {
        $output = (string) $run->output;
        $project = $request->project;
        $flags = $request->stateValue('flags', []);

        if (preg_match('/SECURITY:\s*yes/i', $output)) {
            $flags['security'] = true;
        }
        if (preg_match('/COMPLEXITY:\s*(low|high)/i', $output, $m)) {
            $request->putState(['complexity' => strtolower($m[1])]);
        }
        $request->putState(['flags' => $flags]);

        $writes = $step['writes'] ?? null;
        $artifact = match (true) {
            $writes === null => null,
            $writes === 'adr' => $this->memory->writeAdr($project, $output),
            $writes === 'architecture' => $this->memory->writeCore($project, 'architecture.md', $output),
            $writes === 'onboarding' => implode(', ', $this->memory->writeOnboarding($project, $output)) ?: $this->memory->writeRunFile($request, 'onboarding.md', 'Onboarding', $output),
            default => $this->memory->writeRunFile($request, ($story && ! empty($step['per_story']) ? sprintf('s%02d-', $story['n']) : '').$writes, Str::headline(Str::beforeLast($writes, '.md')).($story && ! empty($step['per_story']) ? " (story {$story['n']})" : ''), $output),
        };

        if (! empty($step['split_stories'])) {
            $planner = app(StoryPlanner::class);
            $stories = $planner->group($request, $this->memory->splitStories($request, $output));
            $request->putState(['stories' => $stories, 'story' => 0]);
            $planner->sizeBudget($request, count($stories));
            if (collect($stories)->contains('security', true)) {
                $flags['security'] = true;
                $request->putState(['flags' => $flags]);
            }
        }

        if ($step['agent'] === 'writer') {
            foreach ($this->memory->extractLessons($output) as $lesson) {
                $request->learnings()->create(['project_id' => $project->id, 'text' => $lesson, 'status' => 'pending']);
            }
        }

        // Git suggestions for the handoff card (the writer ends with fixed headings).
        if ($request->suggest_git && ($suggestions = $this->parseHandoff($output))) {
            $request->putState(['suggestions' => $suggestions]);
        }

        if ($artifact) {
            $run->forceFill(['artifact' => $artifact])->save();
            $this->broadcaster->run($run);
        }
    }

    /** After a local setup: connect Ghost to the project's database, so agents can use it. Best effort, never fails the run. */
    private function connectEnvironment(WorkRequest $request, AgentRun $run): void
    {
        try {
            $connection = $this->environment->suggest($request->project, (string) $run->output)['connection'];
            $check = $this->environment->check($connection);
            if ($check['ok']) {
                $this->environment->save($request->project, $connection);
            }
            $note = $check['ok']
                ? "Connected to the project's database ({$connection['driver']} on port {$connection['port']}): agents use it from now on."
                : "Could not connect to the project's database: {$check['message']} Connect it on the project page when it runs.";
        } catch (Throwable $e) {
            $note = "Could not connect to the project's database: ".Str::limit($e->getMessage(), 200);
        }
        $request->putState(['setup_connection' => $note]);
        $this->event($run, 'status', ['text' => $note]);
    }

    public static function containersSection(int $max): string
    {
        return "## Containers\nThe project's Docker Compose stack has at most $max services (each one is a container), also when the request lists more. "
            .'Combine processes instead of adding services: the web server, PHP-FPM (or the app server), queue workers, the scheduler and a websocket server '
            .'run in one app container under a process manager such as supervisord, and the frontend is built into that image. '
            .'A typical stack is app, database and cache. Add a service for a tool (mail catcher, admin UI, dev server) only when the stories need it and it fits. '
            .'Ghost counts the services in the compose file after every build step and sends the work back when there are more.';
    }

    /**
     * New projects: the compose file has more services than ghost.max_containers allows. The step goes back to
     * the agent that ran it, twice at most; after that the run goes on and says so.
     *
     * @return bool true when the step was sent back
     */
    private function tooManyContainers(WorkRequest $request, array $step, array $story, AgentRun $run): bool
    {
        $max = (int) config('ghost.max_containers');
        if ($max < 1 || $request->type !== RequestType::NewProject || ($step['mode'] ?? 'read') === 'read') {
            return false;
        }
        $services = $this->environment->services($request->project);
        if (count($services) <= $max) {
            return false;
        }
        $key = 'containers.'.$this->loopKey($step['id'], $story);
        $tries = (int) $request->stateValue($key, 0);
        $list = implode(', ', $services);
        if ($tries >= 2) {
            $this->event($run, 'status', ['text' => 'The compose file still has '.count($services)." services ($list), more than the $max allowed. Going on; merge them yourself or raise GHOST_MAX_CONTAINERS.", 'tone' => 'amber']);

            return false;
        }
        $request->putState([$key => $tries + 1]);
        $this->event($run, 'status', ['text' => 'The compose file has '.count($services)." services, more than the $max allowed. Back to {$run->agent->name} to merge them.", 'tone' => 'amber']);
        $this->dispatchStep($request, $step['id'], 'The compose file has '.count($services)." services ($list), but this project may have at most $max. "
            ."Merge them down to $max or fewer: run the extra processes in the app container under a process manager, and update the README and architecture notes to match. "
            .'Keep everything the stories need working.');

        return true;
    }

    /** @return bool true when the verdict sent the run elsewhere */
    private function checkVerdict(WorkRequest $request, WorkflowDefinition $definition, array $step, array $story, AgentRun $run): bool
    {
        $verdict = $step['verdict'] ?? null;
        if (! $verdict || ! preg_match('/'.$verdict['fail'].'/i', (string) $run->output)) {
            return false;
        }

        $retry = $verdict['retry'];

        // You left the fix step out: no loop. The findings go on the handoff card instead.
        if (! $request->runsPhase($retry)) {
            $findings = $request->stateValue('findings', []);
            $findings[] = ['step' => $step['id'], 'agent' => $run->agent->name, 'story' => $story['n'] ?? null, 'text' => Str::limit((string) $run->output, 4000)];
            $request->putState(['findings' => $findings]);
            $this->event($run, 'status', ['text' => "Findings kept for the handoff card: {$retry} is not in this request's phases, so nothing loops back."]);

            return false;
        }

        $loopKey = $this->loopKey($retry, $story);
        $rounds = (int) $request->stateValue("loops.$loopKey", 0) + 1;
        $request->putState(["loops.$loopKey" => $rounds]);
        $findings = "The {$run->agent->name} found problems:\n".$run->output;
        $awaiting = ['step' => $step['id'], 'retry' => $retry, 'loop_key' => $loopKey, 'findings' => $findings];

        if (($gate = $verdict['gate'] ?? null) && $request->gateEnabled($gate)) {
            $this->ask($request, 'review', 'Code review findings', (string) $run->output, $run, $awaiting);

            return true;
        }

        $this->climb($request, $definition, $step, $story, $run, $retry, $loopKey, $rounds, $findings);

        return true;
    }

    /**
     * The fix ladder, per story. A failing check never ends in "continue anyway": every round uses more.
     * 1: the same developer, one tier up. 2: another engine, deep tier. 3: the Architect finds the root
     * cause (CODE, TEST or ENVIRONMENT). 4: another engine again, with the diagnosis. 5: pause and say
     * what was tried; "continue" starts fresh rounds. A round that changed no files goes to diagnosis at once.
     */
    private function climb(WorkRequest $request, WorkflowDefinition $definition, array $step, array $story, AgentRun $run, string $retry, string $loopKey, int $rounds, string $findings): void
    {
        $diagnosis = $request->stateValue("diagnosis.$loopKey");
        $stale = $rounds >= 2 && $request->stateValue("changed.$loopKey") === false;
        $developer = $this->agentFor($request, $definition->step($retry))->name;

        if (! $diagnosis && ($rounds >= 3 || $stale)) {
            $request->putState(['diagnosing' => [
                'loop_key' => $loopKey, 'check' => $step['id'], 'retry' => $retry, 'rounds' => $rounds,
                'checker' => $run->agent->name, 'findings' => Str::limit($findings, 8000),
            ]]);
            $this->event($run, 'status', ['text' => ($stale ? 'The last fix round changed no files.' : "{$run->agent->name} still reports problems after ".($rounds - 1).' fix rounds.')
                .' The Architect is looking for the root cause before the next round.']);
            $this->continueWith($request, 'diagnose', null);

            return;
        }

        $feedback = $diagnosis ? $findings."\n\n## Diagnosis by the Architect\n".$diagnosis : $findings;

        if ($rounds === 1) {
            $this->event($run, 'status', ['text' => "Fix round 1: $developer fixes it on a higher tier."]);
            $this->dispatchStep($request, $retry, $feedback);

            return;
        }

        if ($rounds <= 4) {
            $engine = $this->escalate($request, $retry, $story, $loopKey, 'fix round '.$rounds);
            $this->event($run, 'status', ['text' => "Fix round $rounds: $developer on $engine, deep tier".($diagnosis ? ', with the diagnosis.' : '.')]);
            $this->dispatchStep($request, $retry, $feedback);

            return;
        }

        $tried = $request->runs()->where('step', $retry)->when(isset($story['n']), fn ($q) => $q->where('story', $story['n']))->orderBy('id')->get(['engine', 'tier']);
        $lines = $tried->values()->map(fn ($r, $i) => '- '.($i === 0 ? 'First build' : "Fix round $i").": {$r->engine} ({$r->tier})")->implode("\n");
        $this->hold($request, $retry, $feedback, 'stuck',
            "{$run->agent->name} still reports problems on ".$this->where($retry, $story, $request).' after '.($rounds - 1)." fix rounds. What I tried:\n$lines"
            .($diagnosis ? "\n\nThe Architect's diagnosis:\n".Str::limit($diagnosis, 800) : '')
            ."\n\nI paused the run here rather than move on with failing checks. Tell me how to fix it, or say “continue” to start fresh fix rounds.",
            null, ['reset_loop' => $loopKey]);
    }

    /**
     * Back to whoever is in charge of the cause. CODE: the developer, on another engine, with the diagnosis.
     * TEST: the check's owner runs it again with it. REQUIREMENT: the agent that wrote the story or spec
     * corrects it (once per story; then you decide). ENVIRONMENT: you.
     */
    private function afterDiagnosis(WorkRequest $request, WorkflowDefinition $definition, array $story, AgentRun $run): void
    {
        $ctx = (array) $request->stateValue('diagnosing', []);
        $text = trim((string) $run->output);
        $cause = preg_match('/CAUSE:\s*\**\s*(CODE|TEST|REQUIREMENT|ENVIRONMENT)/i', $text, $m) ? strtoupper($m[1]) : 'CODE';
        $loopKey = $ctx['loop_key'] ?? $this->loopKey('implement', $story);
        $check = $ctx['check'] ?? null;
        $retry = $ctx['retry'] ?? 'implement';
        $request->putState(['diagnosing' => null, "diagnosis.$loopKey" => Str::limit($text, 6000)]);

        if ($cause === 'TEST' && $check) {
            $this->event($run, 'status', ['text' => 'Diagnosis: the code meets the story, the check is wrong. Running the check again with the diagnosis.']);
            $this->continueWith($request, $check, "The Architect looked into why this check keeps failing and found that the code meets the story; the check itself is wrong:\n$text\n\n"
                .'Correct the check where it is wrong (fix wrong tests; never delete or weaken a test only to make it pass) and judge the code against the story only.');

            return;
        }

        if ($cause === 'REQUIREMENT') {
            $this->returnRequirement($request, $definition, $story, $run, $ctx, $loopKey, $text);

            return;
        }

        if ($cause === 'ENVIRONMENT' && $check) {
            $this->hold($request, $check, "The user fixed what the Architect found outside the code:\n$text", 'needs_you',
                ($ctx['checker'] ?? 'The check').' keeps failing on '.$this->where($retry, $story, $request).' for a reason outside the code. The Architect says:'
                ."\n\n".Str::limit($text, 1500)
                ."\n\nDo that, then say “continue” and I'll run ".(self::STEP_NAMES[$check] ?? $check).' again.',
                null, ['reset_loop' => $loopKey]);

            return;
        }

        $engine = $this->escalate($request, $retry, $story, $loopKey, 'after the diagnosis');
        $developer = $this->agentFor($request, $definition->step($retry))->name;
        $this->event($run, 'status', ['text' => "Diagnosis: the code must change. $developer fixes it on $engine, deep tier, with the diagnosis."]);
        $this->continueWith($request, $retry, ($ctx['findings'] ?? '')."\n\n## Diagnosis by the Architect\n$text");
    }

    /** The requirement is the problem: its author corrects it, then the developer builds to it with fresh rounds. */
    private function returnRequirement(WorkRequest $request, WorkflowDefinition $definition, array $story, AgentRun $run, array $ctx, string $loopKey, string $diagnosis): void
    {
        $retry = $definition->step($ctx['retry'] ?? 'implement');
        $perStory = ! empty($retry['per_story']) && ! empty($story['file']);
        $owner = $this->requirementOwner($request, $definition, $perStory);
        $where = $this->where($retry['id'], $story, $request);

        if (! $owner || $request->stateValue("refined.$loopKey")) {
            // Nobody in the run wrote it (you did), or its author already corrected it once: you decide.
            $this->hold($request, $retry['id'], "The user settled the requirement the Architect questioned:\n$diagnosis", 'needs_you',
                'The checks keep failing on '.$where.' because the requirement itself looks wrong. The Architect says:'
                ."\n\n".Str::limit($diagnosis, 1500)
                ."\n\nTell me what it should be, then say “continue”.",
                null, ['reset_loop' => $loopKey]);

            return;
        }

        $file = $perStory ? $story['file'] : $owner['writes'];
        $request->putState(['refining' => ['loop_key' => $loopKey, 'retry' => $retry['id'], 'owner' => $owner['id'], 'per_story' => $perStory, 'file' => $file, 'diagnosis' => Str::limit($diagnosis, 6000)]]);
        $name = Agent::byKey($owner['agent'])->name;
        $this->event($run, 'status', ['text' => "Diagnosis: the requirement is the problem. Back to $name, who wrote it, to correct it."]);
        $this->continueWith($request, 'refine', null);
    }

    /** The step that wrote the stories (split_stories) or the spec the build works from, if it ran in this request. */
    private function requirementOwner(WorkRequest $request, WorkflowDefinition $definition, bool $perStory): ?array
    {
        foreach ($definition->steps as $step) {
            $writesIt = $perStory ? ! empty($step['split_stories']) : in_array($step['writes'] ?? null, self::SPEC_FILES, true);
            if ($writesIt && $request->runs()->where('step', $step['id'])->exists()) {
                return $step;
            }
        }

        return null;
    }

    private function afterRefine(WorkRequest $request, WorkflowDefinition $definition, array $story, AgentRun $run): void
    {
        $ctx = (array) $request->stateValue('refining', []);
        $loopKey = $ctx['loop_key'] ?? $this->loopKey('implement', $story);
        $text = trim((string) $run->output);
        if (! empty($ctx['per_story'])) {
            $this->memory->rewriteStory($request, $ctx['file'], $text);
        } elseif (! empty($ctx['file'])) {
            $this->memory->writeRunFile($request, $ctx['file'], Str::headline(Str::beforeLast($ctx['file'], '.md')).' (corrected)', $text);
        }
        // A corrected requirement gets fresh fix rounds, once: if it fails again the requirement goes to you.
        $request->putState(['refining' => null, "refined.$loopKey" => true, "loops.$loopKey" => 0, "diagnosis.$loopKey" => null, "escalate.$loopKey" => null]);
        $this->event($run, 'status', ['text' => 'Requirement corrected. The developer builds to it now.']);
        $this->continueWith($request, $ctx['retry'] ?? 'implement',
            "The requirement was corrected because it was why the checks kept failing. Build to the corrected version:\n\n$text\n\nWhy it changed:\n".($ctx['diagnosis'] ?? ''));
    }

    /**
     * Next fix on another ready engine than the one that wrote the last attempt (same engine when it is
     * the only one ready). The Router reads escalate.<key> and runs it on the deep tier.
     */
    private function escalate(WorkRequest $request, string $retry, array $story, string $loopKey, string $why): string
    {
        $last = $request->runs()->where('step', $retry)->when(isset($story['n']), fn ($q) => $q->where('story', $story['n']))->latest('id')->value('engine');
        $ready = app(EngineManager::class)->readyAgents();
        $order = array_values(array_unique([...config('ghost.fallback_order', []), ...$ready]));
        $engine = collect($order)->first(fn ($e) => $e !== $last && in_array($e, $ready, true)) ?? $last ?? ($ready[0] ?? 'claude');
        $request->putState(["escalate.$loopKey" => ['engine' => $engine, 'why' => $why]]);

        return $engine;
    }

    private function advance(WorkRequest $request, WorkflowDefinition $definition, string $stepId): void
    {
        $i = $definition->indexOf($stepId);
        $step = $definition->steps[$i];
        $next = $i + 1;

        if (! empty($step['per_story'])) {
            [$start, $end] = $definition->storyBlock($i);
            if ($i === $end) {
                $stories = $request->stateValue('stories', []);
                $story = (int) $request->stateValue('story', 0) + 1;
                if ($story < count($stories)) {
                    $request->putState(['story' => $story]);
                    $next = $start;
                } else {
                    $next = $end + 1;
                }
            }
        }

        if ($next >= count($definition->steps)) {
            $this->finish($request, $definition);

            return;
        }

        $this->setState($request, RequestStatus::Running, $definition->steps[$next]['id']);
        $this->dispatchStep($request, $definition->steps[$next]['id']);
    }

    private function continueWith(WorkRequest $request, string $stepId, ?string $feedback): void
    {
        $this->setState($request, RequestStatus::Running, $stepId);
        $this->dispatchStep($request, $stepId, $feedback);
    }

    /** The one place steps are queued: nothing is dispatched once you pressed Stop. */
    private function dispatchStep(WorkRequest $request, string $stepId, ?string $feedback = null): void
    {
        $request->refresh();
        if ($request->stateValue('stopped') || ! $request->status->isActive()) {
            return;
        }
        RunWorkflowStep::dispatch($request->id, $stepId, $feedback);
    }

    private function finish(WorkRequest $request, WorkflowDefinition $definition): void
    {
        // A question's result is the answer itself, a local setup's the DevOps report, not a change report.
        $summary = $request->type->singleStep()
            ? (string) $request->runs()->where('status', RunStatus::Succeeded)->latest('id')->value('output')
            : $this->summary($request);
        if ($note = $request->stateValue('setup_connection')) {
            $summary .= "\n\n## Ghost\n$note";
        }
        // The changes are on disk, but the app you open may still run an older build: say so plainly.
        if ($request->type !== RequestType::Question && ($stale = $this->environment->staleNote($request->project)) !== '') {
            $summary = "$stale\n\n$summary";
        }
        $request->forceFill(['summary' => Str::limit($summary, 8000)])->save();

        if ($definition->gate === 'handoff') {
            $payload = $this->handoff($request, $definition);
            $this->memory->writeRunFile($request, 'handoff.md', 'Ready for you', $this->handoffMarkdown($payload));
            // No git suggestions wanted: no card to click through either. The run just finishes.
            if ($request->gateEnabled('handoff') && $request->suggest_git) {
                $this->ask($request, 'handoff', 'Ready for you', $summary, $request->runs()->latest('id')->first(), ['step' => null], $payload);

                return;
            }
        } elseif ($definition->gate && $request->gateEnabled($definition->gate)) {
            $title = $definition->gate === 'memory' ? 'Check the project memory' : 'Review the result';
            $this->ask($request, 'final', $title, $summary, $request->runs()->latest('id')->first(), ['step' => null]);

            return;
        }

        $this->complete($request, RequestStatus::Completed);
    }

    // Handoff ----------------------------------------------------------------

    /**
     * The "Ready for you" card: diff stat against where the run started, verdicts, findings you left
     * unfixed, and suggested git text. Ghost suggests; you copy and run git yourself.
     */
    private function handoff(WorkRequest $request, WorkflowDefinition $definition): array
    {
        $path = $request->project->path;
        $repo = $this->git->isRepo($path);

        $verdicts = [];
        foreach ($definition->steps as $step) {
            if (empty($step['verdict'])) {
                continue;
            }
            $last = $request->runs()->where('step', $step['id'])->where('status', RunStatus::Succeeded)->latest('id')->first();
            if (! $last) {
                continue;
            }
            preg_match_all('/\b(VERDICT|TESTS|SECURITY):\s*(PASS|CHANGES|FAIL)\b/i', (string) $last->output, $m);
            $verdicts[] = [
                'step' => $step['id'],
                'agent' => $last->agent?->name,
                'result' => $m[0] ? strtoupper(end($m[1]).': '.end($m[2])) : null,
                'ok' => ! preg_match('/'.$step['verdict']['fail'].'/i', (string) $last->output),
            ];
        }

        $suggestions = $request->stateValue('suggestions') ?: ($request->suggest_git ? $this->suggestViaAgent($request) : null);

        return [
            'start_branch' => $request->start_branch,
            'start_head' => $request->start_head,
            'base' => $this->baseLabel($request),
            'repo' => $repo,
            'diff_stat' => $repo ? $this->git->diffStat($path, $request->diffBase(), $this->runPaths($request)) : '',
            // The run's own files, so the suggested `git add` stages those and not your other work.
            'paths' => $repo ? $this->runPaths($request) : null,
            'status' => $repo ? $this->git->status($path) : '',
            'verdicts' => $verdicts,
            'findings' => $request->stateValue('findings', []),
            // Null when you said you will not commit: the card then shows no git text.
            'suggestions' => $request->suggest_git ? $this->withFallbacks($request, $suggestions ?? [], $verdicts) : null,
        ];
    }

    /**
     * One fast-tier writer call just for git text, when the docs step did not run. Only when Ghost
     * changed code in this request (an edit phase ran); review/test-only requests get the defaults.
     */
    private function suggestViaAgent(WorkRequest $request): ?array
    {
        $edited = $request->runs()->where('status', RunStatus::Succeeded)->whereIn('step', ['implement', 'scaffold', 'reproduce'])->exists();
        // An edit step that changed no files (.aiw/ notes aside) leaves nothing to commit: skip the writer.
        $paths = $this->git->isRepo($request->project->path) ? $this->runPaths($request) : null;
        $changed = $paths === null ? $edited : array_filter($paths, fn ($f) => ! str_starts_with($f, '.aiw/')) !== [];
        if (! $edited || ! $changed) {
            return null;
        }

        $step = [
            'id' => 'handoff', 'agent' => 'writer', 'tier' => 'fast', 'mode' => 'read', 'reads' => ['request', 'diff'],
            'task' => 'Suggest git text for this change. The user does all git themselves; do not run git commands that change anything. '
                .'Answer with exactly these level-2 headings: "## Branch" (one branch name, e.g. feat/short-slug), '
                .'"## Commit message" (one Conventional Commit message), "## PR title" and "## PR body".',
        ];
        try {
            $run = $this->runner->run($request, Agent::byKey('writer'), $step, $this->prompt($request, $step, [], null, []));
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return $run->status === RunStatus::Succeeded ? $this->parseHandoff((string) $run->output) : null;
    }

    /** @return array<string, string>|null keys branch, commit, pr_title, pr_body */
    private function parseHandoff(string $text): ?array
    {
        if (! preg_match('/^##\s*(Branch|Commit message)\s*$/mi', $text)) {
            return null;
        }
        $names = implode('|', array_map('preg_quote', self::HANDOFF_HEADINGS));
        $parts = preg_split('/^##\s*('.$names.')\s*$/mi', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = [];
        for ($i = 1; $i < count($parts) - 1; $i += 2) {
            $key = array_search(strtolower(trim($parts[$i])), array_map('strtolower', self::HANDOFF_HEADINGS), true);
            // Stop each section at the next level-2 heading that is not ours (e.g. "## Lessons").
            $body = preg_split('/^##\s/m', $parts[$i + 1])[0];
            $body = trim(preg_replace('/^```[a-z]*\s*$/mi', '', $body));
            if ($key && $body !== '') {
                $out[$key] = $body;
            }
        }
        if (isset($out['branch'])) {
            $out['branch'] = $this->cleanBranch($out['branch']);
        }
        if (isset($out['pr_title'])) {
            $out['pr_title'] = trim(strtok($out['pr_title'], "\n"), " `\"'");
        }

        return array_filter($out) ?: null;
    }

    private function cleanBranch(string $text): string
    {
        $line = trim(strtok(trim($text), "\n"), " `\"'");
        $line = preg_replace('/^git\s+(switch\s+-c|checkout\s+-b)\s+/', '', $line);
        $line = preg_replace('#[^A-Za-z0-9._/-]+#', '-', $line);

        return Str::limit(trim($line, '-./'), 60, '');
    }

    private function withFallbacks(WorkRequest $request, array $s, array $verdicts): array
    {
        $kind = match ($request->type) {
            RequestType::Bugfix => 'fix',
            RequestType::Adjustment => 'chore',
            default => 'feat',
        };
        $subject = Str::limit(Str::lcfirst(Str::squish($request->title)), 64, '');
        $checks = collect($verdicts)->map(fn ($v) => "- {$v['step']}: ".($v['result'] ?? ($v['ok'] ? 'pass' : 'changes')))->implode("\n");

        return [
            'branch' => ($s['branch'] ?? '') ?: $kind.'/'.Str::slug(Str::limit($request->title, 40, '')),
            'commit' => ($s['commit'] ?? '') ?: "$kind: $subject",
            'pr_title' => ($s['pr_title'] ?? '') ?: "$kind: $subject",
            'pr_body' => ($s['pr_body'] ?? '') ?: trim("## Summary\n".Str::limit($request->body, 1500)."\n\n".($checks ? "## Checks\n$checks" : '')),
        ];
    }

    private function handoffMarkdown(array $p): string
    {
        $s = $p['suggestions'];
        if ($s === null) {
            return trim("Ghost made no commits. Your changes are in the working tree, compared with {$p['base']}.\n\n"
                ."## Changes\n```\n".($p['diff_stat'] ?: '(no changes)')."\n```");
        }

        return trim("Ghost made no commits. Your changes are in the working tree, compared with {$p['base']}.\n\n"
            ."## Changes\n```\n".($p['diff_stat'] ?: '(no changes)')."\n```\n\n"
            .'## Branch'."\n{$s['branch']}\n\n## Commit message\n{$s['commit']}\n\n## PR title\n{$s['pr_title']}\n\n## PR body\n{$s['pr_body']}\n\n"
            ."## Commands (run them yourself)\n```\ngit switch -c {$s['branch']}\n".$this->addCommand($p['paths'] ?? null).' && '.$this->commitCommand().' -m "'.str_replace('"', '\\"', strtok($s['commit'], "\n"))."\"\n```");
    }

    /** `git commit` as the person set in Settings (author and committer); without one, git uses your own config. */
    private function commitCommand(): string
    {
        $as = '';
        foreach (['user.name' => config('ghost.commit_name'), 'user.email' => config('ghost.commit_email')] as $key => $value) {
            $as .= $value ? " -c $key=".escapeshellarg($value) : '';
        }

        return "git$as commit";
    }

    /** `git add` for the run's own files; `-A` only when Ghost has no snapshot from the run's start. */
    private function addCommand(?array $paths): string
    {
        $own = $paths === null ? null : array_values(array_filter($paths, fn ($f) => ! str_starts_with($f, '.aiw/')));

        return $own === null ? 'git add -A' : ($own === [] ? 'git status' : 'git add -- '.implode(' ', array_map('escapeshellarg', $own)));
    }

    /** True when a step that will run (your picked phases, else all) may edit files. */
    private function editsCode(WorkRequest $request): bool
    {
        foreach ($this->definition($request)->steps as $step) {
            if (($step['mode'] ?? 'read') === 'edit' && ($request->phases === null || in_array($step['id'], $request->phases, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Paths this run changed (new, edited or deleted since it started), or null when the run has no
     * snapshot from its start (older runs): then every change in the folder counts.
     */
    private function runPaths(WorkRequest $request): ?array
    {
        $baseline = $request->stateValue('baseline');
        if (! is_array($baseline) || $request->diff_base || ! $this->editsCode($request)) {
            // No snapshot (older run), a base you typed, or a run that only reads (e.g. review-only of
            // your own work): then the whole working tree is what you asked about.
            return null;
        }

        // Files that went back to clean or vanished have nothing left to diff or stage.
        return array_values(array_column(array_filter($this->git->changesSince($request->project->path, $baseline), fn ($c) => ! in_array($c['kind'], ['reverted', 'removed'], true)), 'path'));
    }

    /**
     * The report at the end of a run, in four parts: what was done, what changed, what needs you,
     * and what else to know, then the last agent's own notes (never cut off by a long file list).
     */
    private function summary(WorkRequest $request): string
    {
        $path = $request->project->path;
        $repo = $this->git->isRepo($path);
        $failOn = collect($this->definition($request)->steps)->mapWithKeys(fn ($s) => [$s['id'] => $s['verdict']['fail'] ?? null]);
        $runs = $request->runs()->with('agent')->where('status', RunStatus::Succeeded)->orderBy('id')->get();
        $last = $runs->last();

        // What was done: each step once (its last run), with the verdict it gave.
        $done = [];
        $needs = [];
        foreach ($runs->groupBy('step') as $step => $group) {
            $run = $group->last();
            $who = $run->agent?->name ?? 'Agent';
            preg_match_all('/\b(VERDICT|TESTS|SECURITY):\s*(PASS|CHANGES|FAIL)\b/i', (string) $run->output, $m);
            $verdict = $m[0] ? strtoupper(end($m[1]).': '.end($m[2])) : null;
            $done[] = "- $who: ".str_replace('_', ' ', $step).($verdict ? " · $verdict" : '').($group->count() > 1 ? " ({$group->count()} tries)" : '');
            if (($fail = $failOn[$step] ?? null) && preg_match('/'.$fail.'/i', (string) $run->output)) {
                $needs[] = "- $who did not pass".($verdict ? " ($verdict)" : '').'. Read its notes below, then fix it or run it again.';
            }
        }

        // What changed: only the files this run touched, when Ghost took a snapshot at the start.
        [$changed, $files] = $this->changedFiles($request, $repo);
        if ($files > 0) {
            $needs[] = '- Check the changes and commit them when you are happy. Ghost makes no commits.';
        }

        $good = [];
        if ($request->start_head) {
            $good[] = '- Started on `'.($request->start_branch ?: 'detached HEAD').'` at `'.substr($request->start_head, 0, 7).'`. The changes are in your working tree.';
        } elseif ($repo) {
            $good[] = '- The project has no git commits yet. Commit once so later reports can show exactly what each run changed.';
        }
        foreach ($request->runs()->whereNotNull('artifact')->orderBy('id')->pluck('artifact')->unique() as $file) {
            $good[] = "- Handoff file: `$file`";
        }

        return trim(
            "## What was done\n".($done ? implode("\n", $done) : '- Nothing finished.')
            ."\n\n## What changed\n$changed"
            ."\n\n## Needs you\n".($needs ? implode("\n", $needs) : '- Nothing.')
            .($good ? "\n\n## Good to know\n".implode("\n", $good) : '')
            .($last ? "\n\n## {$last->agent?->name} notes\n".Str::limit(trim((string) $last->output), 3000) : '')
        );
    }

    /**
     * The "What changed" part and how many files it names. At most 20 files are listed.
     *
     * @return array{0: string, 1: int}
     */
    private function changedFiles(WorkRequest $request, bool $repo): array
    {
        if (! $repo) {
            return ['- Not a git repository, so Ghost cannot list the changed files.', 0];
        }
        $baseline = $request->stateValue('baseline');
        if (is_array($baseline) && ! $request->diff_base) {
            $changes = array_values(array_filter($this->git->changesSince($request->project->path, $baseline), fn ($c) => $c['kind'] !== 'reverted'));
            $lines = array_map(fn ($c) => "- `{$c['path']}` {$c['kind']}", $changes);
        } else {
            // A base you typed, or an older run without a snapshot: the working tree against that base.
            $stat = $this->git->diffStat($request->project->path, $request->diffBase(), $this->runPaths($request));
            $lines = array_values(array_filter(array_map(function ($l) {
                $l = trim($l);

                return $l === '' || preg_match('/^\d+ files? changed/', $l) ? null : '- `'.trim(strtok($l, '|')).'` '.trim((string) strtok(''));
            }, explode("\n", $stat))));
        }
        $count = count($lines);
        if ($count === 0) {
            return ['- No files changed.', 0];
        }
        $shown = array_slice($lines, 0, 20);
        if ($count > 20) {
            $shown[] = '- … and '.($count - 20).' more. Open the run for the full list.';
        }

        return ["$count ".($count === 1 ? 'file' : 'files').":\n".implode("\n", $shown), $count];
    }

    /** Where "request changes" on the final card goes: the last edit step you picked, else your last picked step. */
    private function lastEditStep(WorkRequest $request, WorkflowDefinition $definition): ?string
    {
        $picked = array_values(array_filter($definition->steps, fn ($s) => $request->runsPhase($s['id'])));
        foreach (array_reverse($picked) as $step) {
            if (in_array($step['mode'] ?? 'read', ['edit', 'infra'], true)) {
                return $step['id'];
            }
        }

        return $picked ? end($picked)['id'] : null;
    }

    private function gateTitle(string $gate, array $step): string
    {
        return match ($gate) {
            'plan' => ! empty($step['split_stories']) ? 'Approve the plan and stories' : 'Approve the plan',
            'architecture' => 'Approve the architecture and ADRs',
            'memory' => 'Check the project memory',
            'environment' => 'Set up Docker and the database',
            default => 'Approve '.$step['id'],
        };
    }

    private function ask(WorkRequest $request, string $kind, string $title, string $details, ?AgentRun $run, array $awaiting, ?array $payload = null): void
    {
        $request->putState(['awaiting' => $awaiting + ['kind' => $kind]]);
        $approval = $request->approvals()->create([
            'agent_run_id' => $run?->id,
            'kind' => $kind,
            'title' => $title,
            'details' => $details,
            'payload' => $payload,
            'status' => ApprovalStatus::Pending,
        ]);
        $approval->setRelation('workRequest', $request);
        $this->broadcaster->approval($approval);

        $this->setState($request, RequestStatus::NeedsApproval, $awaiting['step'] ?? $request->current_step);
    }

    private function setState(WorkRequest $request, RequestStatus $status, ?string $step): void
    {
        $request->forceFill(['status' => $status, 'current_step' => $step])->save();
        $this->broadcaster->request($request);
    }

    private function complete(WorkRequest $request, RequestStatus $status): void
    {
        $request->forceFill(['status' => $status, 'current_step' => null, 'pause_requested' => false])->save();
        $this->broadcaster->request($request);
        $this->memory->recordRun($request, (string) $request->summary);

        // A request you queued behind this one starts when this one ends normally; never after Stop.
        if (in_array($status, [RequestStatus::Completed, RequestStatus::Rejected], true)) {
            $next = WorkRequest::where('project_id', $request->project_id)->where('status', RequestStatus::Waiting)->orderBy('id')->first();
            if ($next) {
                $next->setRelation('project', $request->project);
                $this->startWaiting($next);
            }
        }
    }

    // Git guard --------------------------------------------------------------

    /** @return array{branch: ?string, head: ?string}|null */
    private function gitState(WorkRequest $request): ?array
    {
        $path = $request->project->path;

        return $this->git->isRepo($path) ? ['branch' => $this->git->currentBranch($path), 'head' => $this->git->head($path)] : null;
    }

    /** Red event and a message when the step moved HEAD or switched branch. Null when git is as it was. */
    private function guard(WorkRequest $request, AgentRun $run, ?array $before): ?string
    {
        if ($before === null || ($after = $this->gitState($request)) === $before) {
            return null;
        }
        $show = fn (?array $s) => (($s['branch'] ?? null) ?: 'detached').' @ '.(($s['head'] ?? null) ? substr($s['head'], 0, 7) : 'no commits');
        $text = 'Agent changed git state: '.$show($before).' -> '.$show($after);
        $this->event($run, 'status', ['text' => $text, 'tone' => 'red', 'guard' => true, 'before' => $before, 'after' => $after]);

        return $text;
    }

    private function event(AgentRun $run, string $type, array $payload): void
    {
        $event = $run->events()->create(['type' => $type, 'payload' => $payload]);
        $this->broadcaster->runEvent($run, $event);
    }
}
