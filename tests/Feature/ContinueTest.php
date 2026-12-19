<?php

namespace Tests\Feature;

use App\Engines\EngineManager;
use App\Engines\EngineResult;
use App\Enums\RequestStatus;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\WorkRequest;
use App\Workflows\WorkflowRunner;
use Illuminate\Support\Facades\Cache;
use Tests\Support\WorkflowTestCase;

/**
 * A plan limit moves the step to another engine; review can fall back to the author's vendor;
 * failed runs continue where they ended; "continue" typed in the request box never starts a new project.
 */
class ContinueTest extends WorkflowTestCase
{
    private const CLAUDE_LIMIT = "You've hit your 5-hour limit · resets 12:40pm (UTC)";

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    private function claudeLimited(): string
    {
        return json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'result' => self::CLAUDE_LIMIT])."\n";
    }

    public function test_claude_plan_limit_message_counts_as_a_rate_limit(): void
    {
        $this->assertTrue(EngineResult::isLimitMessage(self::CLAUDE_LIMIT));
        $this->assertTrue(EngineResult::isLimitMessage('You have hit your weekly limit'));
        $this->assertFalse(EngineResult::isLimitMessage('Test limits: max 3 items per page'));

        $this->travelTo('2026-12-17 09:39:00');
        $until = app(EngineManager::class)->resetTime(self::CLAUDE_LIMIT);
        $this->assertSame('2026-12-17 12:40:00', $until->format('Y-m-d H:i:s'));
    }

    public function test_codex_limit_wording_gives_its_reset_time(): void
    {
        $engines = app(EngineManager::class);
        $this->travelTo('2026-12-18 16:00:00');
        $message = 'You’ve hit your usage limit. To continue using Codex, start a free trial of Plus today, or try again at Jan 12th, 2027 4:01 PM.';
        $this->assertTrue(EngineResult::isLimitMessage($message));
        $this->assertSame('2027-01-12 16:01:00', $engines->resetTime($message)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-20 19:05:00', $engines->resetTime('try again in 2 days 3 hours 5 minutes.')->format('Y-m-d H:i:s'));
        // Never blocked for more than a month.
        $this->assertSame('2027-01-18 16:00:00', $engines->resetTime('try again at Mar 1st, 2027 9:00 AM')->format('Y-m-d H:i:s'));
    }

    public function test_a_crash_is_not_blamed_on_another_engines_quota(): void
    {
        // Codex is out of quota, but the step crashed on Claude for another reason: say that reason.
        $this->fakeAgents();
        app(EngineManager::class)->markOutOfQuota('codex', 'You’ve hit your usage limit, try again at Jan 12th, 2027 4:01 PM.');
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->json('data.id');
        $request = WorkRequest::find($id);
        $request->forceFill(['status' => RequestStatus::Running])->save();
        $run = $request->runs()->create(['agent_id' => Agent::first()->id, 'step' => 'implement', 'engine' => 'claude', 'status' => RunStatus::Running, 'prompt' => '-', 'started_at' => now()]);

        app(WorkflowRunner::class)->holdAfterCrash($request, 'implement', null, new \RuntimeException('Unable to encode attribute [findings]'));

        $request->refresh();
        $this->assertSame(RequestStatus::Paused, $request->status);
        $this->assertSame('error', $request->stateValue('hold.why'));
        $this->assertStringContainsString('Unable to encode attribute', $request->stateValue('hold.text'));
        $this->assertStringNotContainsString('quota', $request->stateValue('hold.text'));
        $this->assertSame(RunStatus::Failed, $run->fresh()->status, 'the cut-short run no longer shows as running');
    }

    public function test_a_limited_engine_hands_the_step_to_the_next_one_and_is_skipped_after(): void
    {
        $this->fakeAgents(stream: fn ($step, $bin) => $bin === 'claude' ? $this->claudeLimited() : null);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement', 'review'], 'suggest_git' => false])->json('data.id');

        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Completed, $request->status);
        $implement = $request->runs()->where('step', 'implement')->orderBy('id')->get();
        // Tried on Claude once, then Codex took the step.
        $this->assertSame(['claude', 'codex'], $implement->pluck('engine')->all());
        $this->assertNotNull(app(EngineManager::class)->outOfQuota('claude'));

        // Review prefers another vendor than Codex, but Claude is out of quota: Codex reviews, nothing fails.
        $review = $request->runs()->where('step', 'review')->get();
        $this->assertSame(['codex'], $review->pluck('engine')->all());
        $this->assertSame(1, collect($this->calls)->where('bin', 'claude')->count());
    }

    public function test_out_of_quota_pauses_never_fails_and_continue_in_chat_picks_it_up(): void
    {
        // Every engine is out of quota at the rework: the run waits there instead of failing.
        Agent::query()->update(['default_engine' => 'claude']);
        $implements = 0;
        $this->fakeAgents(
            ['review' => ['VERDICT: CHANGES - Missing focus style on the note field']],
            stream: function ($step) use (&$implements) {
                if ($step === 'implement' && ++$implements === 2) {
                    return $this->claudeLimited();
                }

                return null;
            },
        );
        config(['ghost.engines.codex.enabled' => false]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement', 'review'], 'suggest_git' => false])->json('data.id');
        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Paused, $request->status);
        $this->assertSame('quota', $request->stateValue('hold.why'));
        $this->assertStringContainsString("I'll continue by myself", $request->stateValue('hold.text'));
        $this->assertSame('implement', $request->pending_step);

        // "continue" while every engine is still out: Ghost says when, and waits.
        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'continue'])
            ->assertOk()->assertJsonPath('data.kind', 'info');
        $this->assertSame(RequestStatus::Paused, $request->fresh()->status);

        // Quota back: "continue" picks up the rework with the reviewer's notes. No new request, no planning.
        Cache::flush();
        $reply = $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'continue'])->assertOk();
        $this->assertSame('continued', $reply->json('data.kind'));
        $this->assertStringContainsString("Continuing #$id", $reply->json('data.reply'));

        $request->refresh();
        $this->assertSame(RequestStatus::Completed, $request->status);
        $this->assertSame(1, WorkRequest::count());
        $this->assertSame(['implement', 'review', 'implement', 'implement', 'review'], $request->runs()->orderBy('id')->pluck('step')->all());
        $rework = $request->runs()->where('step', 'implement')->orderByDesc('id')->first();
        $this->assertStringContainsString('Missing focus style on the note field', $rework->prompt);
    }

    public function test_an_agent_error_is_retried_once_then_pauses_with_the_reason(): void
    {
        $this->fakeAgents(stream: fn ($step) => $step === 'implement'
            ? json_encode(['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true, 'result' => 'Tool crashed'])."\n"
            : null);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->json('data.id');

        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Paused, $request->status);
        $this->assertSame('error', $request->stateValue('hold.why'));
        $this->assertStringContainsString('Tool crashed', $request->stateValue('hold.text'));
        // Once by itself, then it waits for you.
        $this->assertSame(2, $request->runs()->where('step', 'implement')->count());
    }

    public function test_a_failed_run_from_before_continues_at_its_step_with_its_feedback(): void
    {
        $this->fakeAgents();
        $failed = $this->failedRun();
        $failed->runs()->create(['agent_id' => Agent::first()->id, 'step' => 'implement', 'engine' => 'claude', 'status' => 'failed',
            'prompt' => "# Task\nFix\n\n## Fix this first\nThe Code Reviewer found problems:\n## Findings\n- Round half up\n\n_Work in the current folder._", 'output' => self::CLAUDE_LIMIT]);

        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'continue'])->assertOk()->assertJsonPath('data.kind', 'continued');

        $rerun = $failed->runs()->orderByDesc('id')->first();
        $this->assertStringContainsString('- Round half up', $rerun->prompt);
        $this->assertSame(1, WorkRequest::count());
    }

    public function test_chat_answers_new_messages_notes_and_unclear_continues(): void
    {
        $this->fakeAgents();
        // Nothing to continue and a normal message: the composer starts a new request.
        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'Add a CSV export of orders'])->assertJsonPath('data.kind', 'new');
        // "continue" with nothing to continue: Ghost asks, offers to start something new.
        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'continue'])
            ->assertJsonPath('data.kind', 'ask')->assertJsonPath('data.choices', []);

        // A run at work: your message is a note for the agent, and "continue" gets an answer, not a new run.
        $running = WorkRequest::create(['project_id' => $this->project->id, 'type' => 'bugfix', 'workflow' => 'bugfix', 'title' => 'Fix rounding', 'body' => 'Fix rounding',
            'status' => RequestStatus::Running, 'current_step' => 'implement', 'state' => ['stories' => [], 'story' => 0]]);
        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'Use half-up rounding'])->assertJsonPath('data.kind', 'message');
        $this->assertSame(['Use half-up rounding'], $running->fresh()->stateValue('messages'));
        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'continue'])->assertJsonPath('data.kind', 'info');
        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'stop it'])->assertJsonPath('data.kind', 'confirm_stop');
        $this->assertSame(1, WorkRequest::count());
    }

    public function test_typing_continue_continues_the_one_failed_run(): void
    {
        $failed = $this->failedRun();

        $res = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'continue', 'type' => 'auto'])->assertOk();

        $this->assertTrue($res->json('continued'));
        $this->assertSame($failed->id, $res->json('data.id'));
        $this->assertSame(1, WorkRequest::count());
        $this->assertNotSame(RequestStatus::Failed, $failed->fresh()->status);
    }

    public function test_ghost_asks_which_run_when_not_sure(): void
    {
        $older = $this->failedRun('Build the dispute portal');
        $newer = $this->failedRun('Add CSV export');

        // Two runs could be meant: choices, newest first, and nothing starts.
        $res = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'continue', 'type' => 'auto'])->assertStatus(409);
        $this->assertSame('continue', $res->json('hint'));
        $this->assertSame([$newer->id, $older->id], array_column($res->json('choices'), 'id'));
        $this->assertSame(2, WorkRequest::count());

        // More than the bare word: Ghost asks even with one run.
        $newer->forceFill(['status' => RequestStatus::Completed])->save();
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'continue the export with codex', 'type' => 'auto'])
            ->assertStatus(409)->assertJsonPath('choices.0.id', $older->id);

        // You chose "Start a new request with this text": it is a new request.
        $this->fakeAgents();
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'continue', 'type' => 'adjustment', 'intent' => 'new'])->assertCreated();
        $this->assertSame(3, WorkRequest::count());
    }

    public function test_an_earlier_continue_request_is_not_offered(): void
    {
        $real = $this->failedRun('Build the dispute portal');
        $this->failedRun('continue', 'continue');

        $res = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'continue', 'type' => 'auto'])->assertOk();
        $this->assertSame($real->id, $res->json('data.id'));
    }

    private function failedRun(string $title = 'Fix rounding', string $body = 'Fix rounding in totals'): WorkRequest
    {
        $this->fakeAgents();

        return WorkRequest::create([
            'project_id' => $this->project->id, 'type' => 'bugfix', 'workflow' => 'bugfix', 'title' => $title, 'body' => $body,
            'status' => RequestStatus::Failed, 'current_step' => 'implement', 'phases' => ['implement'], 'suggest_git' => false,
            'gates' => config('ghost.gates'), 'state' => ['stories' => [], 'story' => 0, 'loops' => [], 'flags' => []],
        ]);
    }
}
