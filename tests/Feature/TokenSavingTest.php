<?php

namespace Tests\Feature;

use App\Engines\Router;
use App\Models\Agent;
use App\Models\WorkRequest;
use App\Services\AgentRunner;
use Tests\Support\WorkflowTestCase;

/** Fix rounds continue the developer's session when it is cheaper, QA stays on its tier, agents do not narrate. */
class TokenSavingTest extends WorkflowTestCase
{
    /** @return list<array> the claude commands of the implement step, after one failed review */
    private function fixRound(int $context = 40000, string $model = 'claude-opus-5-5', bool $sessionGone = false): array
    {
        Agent::byKey('backend')->update(['tier' => 'deep']); // the retry stays on the same model
        $commands = [];
        $this->fakeAgents(['review' => ["VERDICT: CHANGES\n- a", 'VERDICT: PASS']], function (string $step, string $bin, array $cmd) use (&$commands) {
            if ($step === 'implement' && $bin === 'claude') {
                $commands[] = $cmd;
            }
        }, stream: function (string $step, string $bin) use (&$commands, $context, $model, $sessionGone) {
            if ($step !== 'implement' || $bin !== 'claude') {
                return null;
            }

            return $sessionGone && in_array('--resume', end($commands), true) ? ['', 1] : [$this->claudeSession($context, $model), 0];
        });
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'The title field is required error', 'type' => 'bugfix', 'phases' => ['implement', 'review']])->assertCreated();

        return $commands;
    }

    private function claudeSession(int $context, string $model): string
    {
        return implode("\n", array_map('json_encode', [
            ['type' => 'system', 'subtype' => 'init', 'session_id' => 'sess-1', 'model' => $model],
            ['type' => 'assistant', 'message' => ['content' => [], 'usage' => ['input_tokens' => 0, 'cache_read_input_tokens' => $context]]],
            ['type' => 'assistant', 'parent_tool_use_id' => 'sub', 'message' => ['content' => [], 'usage' => ['input_tokens' => 999999]]],
            ['type' => 'result', 'subtype' => 'success', 'result' => 'Done.', 'session_id' => 'sess-1', 'usage' => ['input_tokens' => 100, 'output_tokens' => 5]],
        ]))."\n";
    }

    public function test_the_first_fix_round_continues_the_developers_session(): void
    {
        [$first, $fix] = $this->fixRound();

        $this->assertNotContains('--resume', $first);
        $this->assertSame('sess-1', $fix[array_search('--resume', $fix, true) + 1]);
        $runs = WorkRequest::sole()->runs()->where('step', 'implement')->orderBy('id')->pluck('prompt');
        $this->assertStringNotContainsString(AgentRunner::CONTINUED, $runs[0]);
        $this->assertStringContainsString(AgentRunner::CONTINUED, $runs[1]);
        $this->assertStringContainsString('## Fix this first', $runs[1]);
    }

    public function test_a_large_session_or_another_model_starts_cold(): void
    {
        $this->assertNotContains('--resume', $this->fixRound(context: 60001)[1]);
        WorkRequest::query()->delete();
        $this->assertNotContains('--resume', $this->fixRound(model: 'claude-sonnet-5-5')[1]);
    }

    public function test_resume_can_be_turned_off(): void
    {
        config(['ghost.resume.enabled' => false]);

        $this->assertNotContains('--resume', $this->fixRound()[1]);
    }

    public function test_a_session_that_is_gone_starts_a_new_one_in_the_same_run(): void
    {
        $commands = $this->fixRound(sessionGone: true);

        $this->assertCount(3, $commands); // build, refused resume, cold start
        $this->assertNotContains('--resume', $commands[2]);
        $fix = WorkRequest::sole()->runs()->where('step', 'implement')->latest('id')->first();
        $this->assertSame('succeeded', $fix->status->value);
        $this->assertStringNotContainsString(AgentRunner::CONTINUED, $fix->prompt);
        $this->assertSame(2, WorkRequest::sole()->runs()->where('step', 'implement')->count());
    }

    public function test_the_test_step_is_never_bumped_but_your_tier_counts(): void
    {
        $request = WorkRequest::create(['project_id' => $this->project->id, 'title' => 'x', 'body' => 'x', 'type' => 'feature', 'status' => 'running', 'state' => ['complexity' => 'high']]);
        $tier = fn (string $agent, string $mode) => app(Router::class)->resolve($request, ['id' => 's', 'agent' => $agent, 'mode' => $mode], Agent::byKey($agent), attempt: 1)->tier;

        $this->assertSame('standard', $tier('qa', 'tests'));
        $this->assertSame('deep', $tier('qa', 'edit')); // QA building tests is a developer like any other
        $this->assertSame('deep', $tier('backend', 'edit'));
        $request->overrides = ['agents' => ['qa' => ['tier' => 'deep']]];
        $this->assertSame('deep', $tier('qa', 'tests'));
    }

    public function test_agents_are_told_not_to_narrate(): void
    {
        $command = $this->fixRound()[0];

        $this->assertStringContainsString(AgentRunner::NO_NARRATION, $command[array_search('--append-system-prompt', $command, true) + 1]);
    }
}
