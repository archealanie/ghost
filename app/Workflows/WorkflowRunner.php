<?php

namespace App\Workflows;

use App\Engines\EngineTask;
use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RunStatus;
use App\Jobs\RunWorkflowStep;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\WorkRequest;
use App\Services\AgentRunner;
use App\Services\Broadcaster;
use App\Services\GitService;
use App\Services\ProjectMemory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Runs any YAML workflow (resources/workflows/*.yaml).
 *
 * Each step: one agent reads its inputs (request, .aiw docs, earlier artifacts, the diff),
 * its final message is saved as the step's handoff file in .aiw/runs/<id>/, code changes are
 * committed on the run's aiw/<id> branch, then verdicts loop back (max 3 rounds, then ask you)
 * and gates stop for your approval. Per-story steps repeat for every story the BA split out.
 *
 * Run state lives in work_requests.state: stories, story, loops, flags, awaiting, messages.
 */
class WorkflowRunner
{
    private const FRONTEND_HINTS = '/\b(ui|ux|vue|css|tailwind|component|page|button|layout|style|modal|form|screen|frontend)\b/i';

    public function __construct(
        private AgentRunner $runner,
        private Broadcaster $broadcaster,
        private ProjectMemory $memory,
        private GitService $git,
    ) {}

    public function definition(WorkRequest $request): WorkflowDefinition
    {
        return WorkflowDefinition::load($request->workflow ?: $request->type->workflow(), $request->project->path);
    }

    public function start(WorkRequest $request): void
    {
        $definition = $this->definition($request);
        $path = $request->project->path;

        // Branch per run. New projects get a repo first; other folders stay as they are.
        if (! $this->git->isRepo($path) && $request->type === RequestType::NewProject) {
            $this->git->init($path);
        }
        if ($this->git->isRepo($path) && $request->type !== RequestType::Onboarding) {
            $base = $this->git->currentBranch($path);
            $branch = 'aiw/'.$request->id.'-'.Str::slug(Str::limit($request->title, 30, ''));
            if ($this->git->startBranch($path, $branch)) {
                $request->forceFill(['branch' => $branch, 'base_branch' => $base])->save();
            }
        }

        $this->memory->writeRunFile($request, 'request.md', $request->title, "- Type: {$request->type->label()}\n- Workflow: {$definition->name}\n\n{$request->body}");
        $request->putState(['stories' => [], 'story' => 0, 'loops' => [], 'messages' => [], 'flags' => []]);

        $this->setState($request, RequestStatus::Queued, $definition->first()['id']);
        RunWorkflowStep::dispatch($request->id, $definition->first()['id']);
    }

    public function runStep(WorkRequest $request, string $stepId, ?string $feedback = null): void
    {
        $request->refresh();
        if (! $request->status->isActive()) {
            return;
        }

        if ($request->pause_requested) {
            $request->forceFill(['pause_requested' => false, 'pending_step' => $stepId, 'pending_feedback' => $feedback])->save();
            $this->setState($request, RequestStatus::Paused, $stepId);

            return;
        }

        $definition = $this->definition($request);
        $step = $definition->step($stepId);

        if (! $this->shouldRun($request, $step)) {
            $this->advance($request, $definition, $stepId);

            return;
        }

        if ($request->budget_tokens && $request->tokensUsed() >= $request->budget_tokens) {
            $this->ask($request, 'budget', 'Token budget reached', 'This run used '.number_format($request->tokensUsed())." of its {$request->budget_tokens} token budget. Approve to raise the budget by half and continue with the {$stepId} step.", null, ['step' => $stepId, 'feedback' => $feedback]);

            return;
        }

        $this->setState($request, RequestStatus::Running, $stepId);

        $agent = $this->agentFor($request, $step);
        $story = ! empty($step['per_story']) ? $this->currentStory($request) : [];
        $loopKey = $this->loopKey($step['id'], $story);
        $attempt = (int) $request->stateValue("loops.$loopKey", 0);

        $messages = $request->stateValue('messages', []);
        if ($messages) {
            $request->putState(['messages' => []]);
        }

        $prompt = $this->prompt($request, $step, $story, $feedback, $messages);
        $run = $this->runner->run($request, $agent, $step, $prompt, $story, $attempt);

        $request->refresh();
        if ($run->status === RunStatus::Stopped) {
            // Switch engine restarts the step; Stop leaves the request stopped.
            if ($request->stateValue('restart') && $request->status->isActive()) {
                $request->putState(['restart' => false]);
                RunWorkflowStep::dispatch($request->id, $stepId, $feedback);
            }

            return;
        }
        if (! $request->status->isActive()) {
            return;
        }
        if ($run->status !== RunStatus::Succeeded) {
            $this->fail($request, "{$agent->name} failed on {$stepId}: ".Str::limit((string) $run->output, 500));

            return;
        }

        $this->handleOutput($request, $step, $story, $run);

        if ($this->checkVerdict($request, $definition, $step, $story, $run)) {
            return;
        }

        if (($gate = $step['gate'] ?? null) && $request->gateEnabled($gate)) {
            $this->ask($request, $gate, $this->gateTitle($gate, $step), (string) $run->output, $run, ['step' => $stepId]);

            return;
        }

        $this->advance($request, $definition, $stepId);
    }

    public function decide(Approval $approval, bool $approved, ?string $feedback = null): void
    {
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
                if ($approved) {
                    $this->complete($request, RequestStatus::Completed);
                } elseif (filled($feedback) && ($retry = $this->lastEditStep($definition))) {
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

            case 'loop':
            case 'review':
                // Approve = send the findings back to the developer. Reject = continue without fixing
                // (or fix your way, when you wrote feedback).
                if ($approved) {
                    $request->putState(['loops.'.$awaiting['loop_key'] => 0]);
                    $this->continueWith($request, $awaiting['retry'], $awaiting['findings'] ?? null);
                } elseif (filled($feedback)) {
                    $this->continueWith($request, $awaiting['retry'], "Your feedback:\n$feedback");
                } else {
                    $this->advance($request, $definition, $step);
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
            $request->forceFill(['pause_requested' => false, 'pending_step' => null, 'pending_feedback' => null])->save();
            $this->continueWith($request, $step, $feedback);

            return;
        }
        $request->forceFill(['pause_requested' => false])->save();
        $this->broadcaster->request($request);
    }

    public function stop(WorkRequest $request): void
    {
        foreach ($request->runs()->where('status', RunStatus::Running)->pluck('id') as $runId) {
            Cache::put(EngineTask::stopKey($runId), true, now()->addHour());
        }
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

    private function shouldRun(WorkRequest $request, array $step): bool
    {
        return match ($step['when'] ?? null) {
            null => true,
            'security_sensitive' => (bool) $request->stateValue('flags.security'),
            'story_security' => (bool) ($this->currentStory($request)['security'] ?? $request->stateValue('flags.security')),
            default => true,
        };
    }

    private function agentFor(WorkRequest $request, array $step): Agent
    {
        $key = $step['agent'];
        if ($key === 'developer') {
            $story = ! empty($step['per_story']) ? $this->currentStory($request) : [];
            $text = ($story['title'] ?? '').' '.$request->title.' '.(empty($story) ? $request->body : '');
            $key = preg_match(self::FRONTEND_HINTS, $text) ? 'frontend' : 'backend';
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

        foreach ($step['reads'] ?? [] as $read) {
            $text = match (true) {
                $read === 'request' => "## Request\n**{$request->title}**\n\n{$request->body}",
                $read === 'diff' => $this->diffSection($request),
                $read === 'story' => $story ? "## Story {$story['n']}: {$story['title']}\n".($story['file'] ? $this->memory->readRunFile($request, $story['file']) : $request->body) : '',
                $read === 'stories' => $this->storiesSection($request),
                str_ends_with($read, '.md') => ($c = $this->memory->readRunFile($request, $read)) !== '' ? "## $read (from earlier step)\n".Str::limit($c, 12000) : '',
                default => ($c = $this->memory->read($project, $read)) !== '' ? "## .aiw/$read\n$c" : '',
            };
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        if ($request->type !== RequestType::Onboarding && ! in_array('request', $step['reads'] ?? [], true)) {
            $parts[] = "## Original request\n{$request->title}";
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
            $parts[] = '_Work in the current folder. Do not commit; Ghost commits on the run branch. Finish with a short summary of what you changed._';
        }

        return implode("\n\n", $parts);
    }

    private function diffSection(WorkRequest $request): string
    {
        $path = $request->project->path;
        $base = $request->base_branch;
        $stat = $this->git->diffStat($path, $base);
        $diff = $this->git->diff($path, $base);

        return $diff === '' ? '' : '## Diff against '.($base ?: 'HEAD')."\n```\n$stat\n```\n\n```diff\n$diff\n```";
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
            $stories = $this->memory->splitStories($request, $output);
            $request->putState(['stories' => $stories, 'story' => 0]);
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

        if (! empty($step['commit']) && $request->branch) {
            $label = $story && ! empty($step['per_story']) ? " story {$story['n']}" : '';
            $sha = $this->git->commitAll($project->path, "aiw({$step['id']}){$label}: ".Str::limit($request->title, 60, ''));
            if ($sha) {
                $run->events()->create(['type' => 'status', 'payload' => ['text' => "Committed $sha on {$request->branch}"]]);
            }
        }

        if ($artifact) {
            $run->forceFill(['artifact' => $artifact])->save();
            $this->broadcaster->run($run);
        }
    }

    /** @return bool true when the verdict sent the run elsewhere */
    private function checkVerdict(WorkRequest $request, WorkflowDefinition $definition, array $step, array $story, AgentRun $run): bool
    {
        $verdict = $step['verdict'] ?? null;
        if (! $verdict || ! preg_match('/'.$verdict['fail'].'/i', (string) $run->output)) {
            return false;
        }

        $retry = $verdict['retry'];
        $loopKey = $this->loopKey($retry, $story);
        $rounds = (int) $request->stateValue("loops.$loopKey", 0) + 1;
        $request->putState(["loops.$loopKey" => $rounds]);
        $findings = "The {$run->agent->name} found problems:\n".$run->output;
        $awaiting = ['step' => $step['id'], 'retry' => $retry, 'loop_key' => $loopKey, 'findings' => $findings];

        if (($gate = $verdict['gate'] ?? null) && $request->gateEnabled($gate)) {
            $this->ask($request, 'review', 'Code review findings', (string) $run->output, $run, $awaiting);

            return true;
        }

        if ($rounds > (int) config('ghost.max_fix_rounds', 3)) {
            $this->ask($request, 'loop', 'Stuck after '.($rounds - 1).' fix rounds', "{$run->agent->name} still reports problems. Approve to try another round, reject to continue anyway, or reject with feedback to steer the fix.\n\n".$run->output, $run, $awaiting);

            return true;
        }

        RunWorkflowStep::dispatch($request->id, $retry, $findings);

        return true;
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
        RunWorkflowStep::dispatch($request->id, $definition->steps[$next]['id']);
    }

    private function continueWith(WorkRequest $request, string $stepId, ?string $feedback): void
    {
        $this->setState($request, RequestStatus::Running, $stepId);
        RunWorkflowStep::dispatch($request->id, $stepId, $feedback);
    }

    private function finish(WorkRequest $request, WorkflowDefinition $definition): void
    {
        $summary = $this->summary($request);
        $request->forceFill(['summary' => Str::limit($summary, 5000)])->save();

        if ($definition->gate && $request->gateEnabled($definition->gate)) {
            $title = $definition->gate === 'memory' ? 'Check the project memory' : ($request->branch ? "Review the result on {$request->branch}" : 'Review the result');
            $this->ask($request, 'final', $title, $summary, $request->runs()->latest('id')->first(), ['step' => null]);

            return;
        }

        $this->complete($request, RequestStatus::Completed);
    }

    private function summary(WorkRequest $request): string
    {
        $path = $request->project->path;
        $stat = $this->git->diffStat($path, $request->base_branch);
        $artifacts = $request->runs()->whereNotNull('artifact')->orderBy('id')->pluck('artifact')->unique();
        $last = $request->runs()->where('status', RunStatus::Succeeded)->latest('id')->first();

        return trim(
            ($request->branch ? "Branch: `{$request->branch}` (from ".($request->base_branch ?: 'HEAD').")\n\n" : '')
            ."## Changes\n".($stat !== '' ? "```\n$stat\n```" : '(no code changes)')
            .($artifacts->isNotEmpty() ? "\n\n## Handoff files\n".$artifacts->map(fn ($a) => "- $a")->implode("\n") : '')
            .($last ? "\n\n## {$last->agent->name}\n".Str::limit((string) $last->output, 3000) : '')
        );
    }

    private function lastEditStep(WorkflowDefinition $definition): ?string
    {
        foreach (array_reverse($definition->steps) as $step) {
            if (in_array($step['mode'] ?? 'read', ['edit', 'infra'], true)) {
                return $step['id'];
            }
        }

        return $definition->steps[0]['id'] ?? null;
    }

    private function gateTitle(string $gate, array $step): string
    {
        return match ($gate) {
            'plan' => ! empty($step['split_stories']) ? 'Approve the plan and stories' : 'Approve the plan',
            'architecture' => 'Approve the architecture and ADRs',
            'memory' => 'Check the project memory',
            default => 'Approve '.$step['id'],
        };
    }

    private function ask(WorkRequest $request, string $kind, string $title, string $details, ?AgentRun $run, array $awaiting): void
    {
        $request->putState(['awaiting' => $awaiting + ['kind' => $kind]]);
        $approval = $request->approvals()->create([
            'agent_run_id' => $run?->id,
            'kind' => $kind,
            'title' => $title,
            'details' => $details,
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

    private function fail(WorkRequest $request, string $reason): void
    {
        $request->forceFill(['status' => RequestStatus::Failed, 'summary' => $reason])->save();
        $this->broadcaster->request($request);
        $this->memory->recordRun($request, $reason);
    }

    private function complete(WorkRequest $request, RequestStatus $status): void
    {
        $request->forceFill(['status' => $status, 'current_step' => null, 'pause_requested' => false])->save();
        $this->broadcaster->request($request);
        $this->memory->recordRun($request, (string) $request->summary);
    }
}
