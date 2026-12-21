<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\AgentRun;
use App\Models\Approval;
use App\Models\WorkRequest;
use App\Services\RequestClassifier;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** Simple prompts finish fast: honest budgets, one-step answers, quick fixes, lighter reviews. */
class SpeedTest extends WorkflowTestCase
{
    public function test_cached_rereads_count_at_a_tenth_against_the_budget(): void
    {
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');

        // The fake Claude run reads 100 fresh + 20 cached tokens and writes 50.
        $run = AgentRun::where('work_request_id', $id)->where('engine', 'claude')->firstOrFail();
        $this->assertSame(120, $run->tokens_in);
        $this->assertSame(20, $run->tokens_cached);

        $request = WorkRequest::find($id);
        $runs = $request->runs()->get();
        $expected = $runs->sum(fn ($r) => $r->tokens_in - $r->tokens_cached + $r->tokens_cached * 0.1 + $r->tokens_out);
        $this->assertSame((int) round($expected), $request->tokensUsed());
        $this->assertLessThan($runs->sum('tokens_in') + $runs->sum('tokens_out'), $request->tokensUsed());
    }

    public function test_the_run_report_lists_tokens_per_agent_run_and_in_total(): void
    {
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan');
        $this->approve('handoff');

        $runs = WorkRequest::find($id)->runs()->orderBy('id')->get();
        $report = File::get($this->dir."/.aiw/runs/$id/summary.md");
        $this->assertGreaterThan(1, $runs->count());
        foreach ($runs as $run) {
            $this->assertMatchesRegularExpression("/^\| #{$run->id} \| {$run->step} \|.*\| {$run->tokens_in} \| {$run->tokens_cached} \| {$run->tokens_out} \|$/m", $report);
        }
        // The Runs page shows the same numbers from the API.
        $response = $this->getJson("/api/requests/$id")->assertOk()
            ->assertJsonPath('data.runs.0.tokens_in', $runs[0]->tokens_in)
            ->assertJsonPath('data.runs.0.tokens_cached', $runs[0]->tokens_cached)
            ->assertJsonPath('data.runs.0.tokens_out', $runs[0]->tokens_out);
        $this->assertSame($runs->pluck('id')->all(), array_column($response->json('data.runs'), 'id'));
        $this->assertStringContainsString('| **Total** | | | | | **'.number_format($runs->sum('tokens_in')).'** | **'.number_format($runs->sum('tokens_cached')).'** | **'.number_format($runs->sum('tokens_out')).'** |', $report);
    }

    public function test_questions_are_recognised_but_requests_for_changes_are_not(): void
    {
        $c = app(RequestClassifier::class);
        $this->project->update(['kind' => 'brownfield']);

        foreach (['what happened? why stopped?', 'whats next for me to do? run docker, db setup, and what??', 'How does the login flow work', 'Explain the folder structure'] as $q) {
            $this->assertSame(RequestType::Question, $c->classify($this->project, $q), $q);
        }
        foreach (['why no edit option. Its todo app with CRUD', 'Can you add a dark mode?', 'The save button is broken', 'Rename the Foo label to Bar'] as $notQ) {
            $this->assertNotSame(RequestType::Question, $c->classify($this->project, $notQ), $notQ);
        }
    }

    public function test_a_question_is_one_read_only_answer_and_no_handoff(): void
    {
        $this->fakeAgents(['implement' => ['Run `docker compose up -d --build`, then open http://localhost:8090.']]);

        // Your Quick fix preset does not apply to a question.
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'whats next for me to do?', 'phase_preset' => 'quick'])->assertCreated()->json('data.id');

        $request = WorkRequest::find($id);
        $this->assertSame(RequestType::Question, $request->type);
        $this->assertSame(['answer'], $this->steps($id));
        $this->assertSame(RequestStatus::Completed, $request->status);
        $this->assertSame('Run `docker compose up -d --build`, then open http://localhost:8090.', $request->summary);
        $this->assertSame(0, Approval::where('work_request_id', $id)->count());
        $this->assertStringContainsString('_This is a read-only step. Do not edit files._', $request->runs()->sole()->prompt);
    }

    public function test_quick_fix_is_build_then_one_combined_check_that_climbs_the_fix_ladder(): void
    {
        $this->fakeAgents(['test' => ['TESTS: FAIL - the build breaks', 'TESTS: FAIL - still broken']]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment', 'phase_preset' => 'quick'])->json('data.id');

        // implement, test (fail), fix round 1, test (fail), fix round 2 on another engine, test (pass). Never "continue anyway".
        $this->assertSame(['implement', 'test', 'implement', 'test', 'implement', 'test'], array_slice($this->steps($id), 0, 6));
        $this->assertSame(0, Approval::where('work_request_id', $id)->where('kind', 'loop')->count());
        $this->assertSame(['agents' => [], 'quick' => true], WorkRequest::find($id)->overrides);
        $this->assertStringContainsString('No separate code review runs in this quick fix', WorkRequest::find($id)->runs()->where('step', 'test')->first()->prompt);
    }

    public function test_reviewer_runs_on_standard_and_goes_deep_only_when_it_pays_off(): void
    {
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phases' => ['implement', 'review']])->json('data.id');
        $this->assertSame('standard', WorkRequest::find($id)->runs()->where('step', 'review')->sole()->tier);
        $this->approve('handoff');

        $this->fakeAgents(['implement' => ['Done. SECURITY: yes']]);
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the login label', 'type' => 'adjustment', 'phases' => ['implement', 'review']])->json('data.id');
        $review = WorkRequest::find($id)->runs()->where('step', 'review')->sole();
        $this->assertSame('deep', $review->tier);
    }

    public function test_no_git_writer_when_the_run_changed_no_files(): void
    {
        $this->initRepo();
        $this->fakeAgents(realGit: true);
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');
        $this->assertSame(['implement'], $this->steps($id));

        $this->approve('handoff');
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
            }
        });
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding again', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');
        $this->assertSame(['implement', 'handoff'], $this->steps($id));
    }
}
