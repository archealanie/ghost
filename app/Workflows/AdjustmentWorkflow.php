<?php

namespace App\Workflows;

use App\Enums\ApprovalStatus;
use App\Enums\RequestStatus;
use App\Enums\RunStatus;
use App\Jobs\RunWorkflowStep;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\WorkRequest;
use App\Services\AgentRunner;
use App\Services\Broadcaster;
use App\Services\ProjectMemory;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Adjustment: a small change to an existing project.
 *
 * analyze (architect) -> [you approve plan] -> implement (backend/frontend dev)
 *   -> review (reviewer) -> test (QA) -> [you approve result] -> done
 * Review "CHANGES" or failing tests loop back to implement, at most MAX_FIX_ROUNDS times.
 */
class AdjustmentWorkflow
{
    public const STEPS = ['analyze', 'implement', 'review', 'test'];

    public const MAX_FIX_ROUNDS = 2;

    private const FRONTEND_HINTS = '/\b(ui|ux|vue|css|tailwind|component|page|button|layout|style|modal|form|screen)\b/i';

    public function __construct(
        private AgentRunner $runner,
        private Broadcaster $broadcaster,
        private ProjectMemory $memory,
    ) {}

    public function start(WorkRequest $request): void
    {
        RunWorkflowStep::dispatch($request->id, 'analyze');
    }

    public function runStep(WorkRequest $request, string $step, ?string $feedback = null): void
    {
        if (! $request->status->isActive()) {
            return;
        }

        $this->setState($request, RequestStatus::Running, $step);

        $run = match ($step) {
            'analyze' => $this->runner->run($request, Agent::byKey('architect'), $step, $this->analyzePrompt($request, $feedback), readOnly: true),
            'implement' => $this->runner->run($request, $this->implementer($request), $step, $this->implementPrompt($request, $feedback)),
            'review' => $this->runner->run($request, Agent::byKey('reviewer'), $step, "Review the uncommitted changes for this request:\n\n{$request->body}", readOnly: true),
            'test' => $this->runner->run($request, Agent::byKey('qa'), $step, "Run the project's tests for this change and report.\n\nRequest:\n{$request->body}"),
        };

        if ($run->status !== RunStatus::Succeeded) {
            $this->fail($request, "{$run->agent->name} failed: ".Str::limit((string) $run->output, 500));

            return;
        }

        $this->advance($request, $step, $run);
    }

    public function decide(Approval $approval, bool $approved, ?string $feedback = null): void
    {
        $approval->update([
            'status' => $approved ? ApprovalStatus::Approved : ApprovalStatus::Rejected,
            'feedback' => $feedback,
            'decided_at' => now(),
        ]);
        $this->broadcaster->approval($approval);

        $request = $approval->workRequest;

        if ($approval->kind === 'plan') {
            $this->setState($request, RequestStatus::Running, $approved ? 'implement' : 'analyze');
            RunWorkflowStep::dispatch($request->id, $approved ? 'implement' : 'analyze', $feedback);

            return;
        }

        // Final result gate.
        if (! $approved && filled($feedback)) {
            $this->setState($request, RequestStatus::Running, 'implement');
            RunWorkflowStep::dispatch($request->id, 'implement', "The user reviewed the result and asked for changes:\n$feedback");

            return;
        }

        $this->finish($request, $approved ? RequestStatus::Completed : RequestStatus::Rejected);
    }

    private function advance(WorkRequest $request, string $step, AgentRun $run): void
    {
        $output = (string) $run->output;

        switch ($step) {
            case 'analyze':
                $this->awaitApproval($request, 'plan', 'Approve the plan', $output, $run);
                break;

            case 'implement':
                RunWorkflowStep::dispatch($request->id, 'review');
                break;

            case 'review':
                if (preg_match('/VERDICT:\s*CHANGES/i', $output) && $this->fixRounds($request) < self::MAX_FIX_ROUNDS) {
                    RunWorkflowStep::dispatch($request->id, 'implement', "The code reviewer asked for changes:\n$output");
                } else {
                    RunWorkflowStep::dispatch($request->id, 'test');
                }
                break;

            case 'test':
                if (preg_match('/TESTS:\s*FAIL/i', $output) && $this->fixRounds($request) < self::MAX_FIX_ROUNDS) {
                    RunWorkflowStep::dispatch($request->id, 'implement', "QA reports failing tests:\n$output");
                } else {
                    $this->awaitApproval($request, 'result', 'Review the result', $this->resultSummary($request, $output), $run);
                }
                break;
        }
    }

    private function awaitApproval(WorkRequest $request, string $kind, string $title, string $details, AgentRun $run): void
    {
        $approval = $request->approvals()->create([
            'agent_run_id' => $run->id,
            'kind' => $kind,
            'title' => $title,
            'details' => $details,
            'status' => ApprovalStatus::Pending,
        ]);
        $approval->setRelation('workRequest', $request);
        $this->broadcaster->approval($approval);

        $this->setState($request, RequestStatus::NeedsApproval, $request->current_step);
    }

    private function fixRounds(WorkRequest $request): int
    {
        return max(0, $request->runs()->where('step', 'implement')->count() - 1);
    }

    private function implementer(WorkRequest $request): Agent
    {
        return Agent::byKey(preg_match(self::FRONTEND_HINTS, $request->title.' '.$request->body) ? 'frontend' : 'backend');
    }

    private function analyzePrompt(WorkRequest $request, ?string $feedback): string
    {
        $prompt = "A user asked for this adjustment to the project:\n\n# {$request->title}\n{$request->body}\n\n"
            ."Read the relevant code and write a concise implementation plan: files to change, what changes, risks, and how to test it. Do not edit any files.";

        return $feedback ? $prompt."\n\nThe user rejected your previous plan with this feedback:\n$feedback" : $prompt;
    }

    private function implementPrompt(WorkRequest $request, ?string $feedback): string
    {
        $plan = $request->runs()->where('step', 'analyze')->where('status', RunStatus::Succeeded)->latest('id')->value('output');

        $prompt = "Implement this adjustment.\n\n# {$request->title}\n{$request->body}\n\n## Approved plan\n$plan\n\n"
            .'Make the changes in the working tree. Do not commit. Finish with a short summary of what you changed.';

        return $feedback ? $prompt."\n\n## Fix this first\n$feedback" : $prompt;
    }

    private function resultSummary(WorkRequest $request, string $qaOutput): string
    {
        $diff = Process::path($request->project->path)->timeout(30)->run(['git', 'diff', '--stat']);
        $stat = $diff->successful() ? trim($diff->output()) : '';

        $impl = $request->runs()->where('step', 'implement')->latest('id')->value('output');

        return trim("## Changes\n".($stat !== '' ? "```\n$stat\n```" : '(no git diff available)')
            ."\n\n## Developer summary\n$impl\n\n## QA\n$qaOutput");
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

    private function finish(WorkRequest $request, RequestStatus $status): void
    {
        $summary = $request->approvals()->where('kind', 'result')->latest('id')->value('details') ?? '';
        $request->forceFill(['status' => $status, 'current_step' => null, 'summary' => Str::limit($summary, 5000)])->save();
        $this->broadcaster->request($request);
        $this->memory->recordRun($request, $summary);
    }
}
