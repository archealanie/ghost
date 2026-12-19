<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** Reviewers judge the current code; failing checks climb the fix ladder and never end in "continue anyway". */
class ReviewLoopTest extends WorkflowTestCase
{
    private function bugfix(): int
    {
        return $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'The title field is required error', 'type' => 'bugfix', 'phases' => ['implement', 'review']])
            ->assertCreated()->json('data.id');
    }

    public function test_an_empty_diff_is_explained_not_reported_as_nothing_to_review(): void
    {
        // A repo with no commits: every file is untracked.
        File::ensureDirectoryExists($this->dir.'/src');
        File::put($this->dir.'/src/Form.vue', '<template />');
        $this->realGit(['init', '-q', '-b', 'main']);
        $this->fakeAgents(realGit: true);

        $id = $this->bugfix();

        $review = WorkRequest::find($id)->runs()->where('step', 'review')->sole()->prompt;
        $this->assertStringContainsString('This run has not changed any files yet.', $review);
        $this->assertStringContainsString('An empty diff is not a finding', $review);
        $this->assertStringContainsString('no commits yet, so every file shows as untracked', $review);
        $this->assertStringContainsString('?? src/', $review);
        $this->assertStringNotContainsString('(no changes yet)', $review);
    }

    public function test_every_agent_knows_it_has_no_docker_or_browser(): void
    {
        $this->fakeAgents();
        $this->bugfix();

        $claude = collect($this->calls)->firstWhere('bin', 'claude')['cmd'];
        $this->assertStringContainsString('with no Docker and no browser', implode(' ', $claude));
    }

    public function test_reviewer_reads_the_developers_notes(): void
    {
        $this->initRepo();
        $this->fakeAgents(['implement' => ['The code was already right: the app runs an old build. Run docker compose up -d --build.']], realGit: true);

        $id = $this->bugfix();

        $this->assertStringContainsString('the app runs an old build', WorkRequest::find($id)->runs()->where('step', 'review')->sole()->prompt);
    }

    public function test_a_fix_round_that_changes_nothing_goes_to_diagnosis_then_other_engines_then_pauses(): void
    {
        $this->initRepo();
        $this->fakeAgents(['review' => array_fill(0, 5, "VERDICT: CHANGES\n- The diff does not fix the bug.")], realGit: true);

        $id = $this->bugfix();

        // Round 2 changed nothing: the Architect looks for the cause at once, then the fix moves between engines.
        $this->assertSame(['implement', 'review', 'implement', 'review', 'diagnose', 'implement', 'review', 'implement', 'review', 'implement', 'review'], $this->steps($id));
        $request = WorkRequest::find($id);
        $implements = $request->runs()->where('step', 'implement')->orderBy('id')->get();
        $this->assertSame(['claude', 'claude', 'codex', 'claude', 'codex'], $implements->pluck('engine')->all());
        $this->assertSame(['deep', 'deep', 'deep'], $implements->slice(2)->pluck('tier')->values()->all());
        $this->assertStringContainsString('## Diagnosis by the Architect', $implements[2]->prompt);
        $diagnose = $request->runs()->where('step', 'diagnose')->sole();
        $this->assertSame('architect', $diagnose->agent->key);
        $this->assertNotSame('claude', $diagnose->engine); // another vendor than the developer
        $this->assertFileExists($this->dir."/.aiw/runs/$id/diagnosis.md");

        // Never "continue anyway": the run pauses and says what it tried.
        $this->assertSame(RequestStatus::Paused, $request->status);
        $this->assertSame('stuck', $request->stateValue('hold.why'));
        $this->assertSame('implement', $request->pending_step);
        $this->assertStringContainsString('What I tried', $request->summary);
        $this->assertSame(0, Approval::where('kind', 'loop')->count());
    }

    public function test_a_fix_round_that_changes_files_moves_to_another_engine_on_round_two(): void
    {
        $this->initRepo();
        $round = 0;
        $this->fakeAgents(['review' => ["VERDICT: CHANGES\n- a", "VERDICT: CHANGES\n- b", 'VERDICT: PASS']], function (string $step) use (&$round) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar".$round++."';\n");
            }
        }, realGit: true);

        $id = $this->bugfix();

        $this->assertSame(['implement', 'review', 'implement', 'review', 'implement', 'review'], array_slice($this->steps($id), 0, 6));
        $implements = WorkRequest::find($id)->runs()->where('step', 'implement')->orderBy('id')->get();
        $this->assertSame(['claude', 'claude', 'codex'], $implements->pluck('engine')->all());
        $this->assertSame('deep', $implements[2]->tier);
        $this->assertSame(0, Approval::where('kind', 'loop')->count());
    }

    public function test_a_wrong_check_is_run_again_with_the_diagnosis(): void
    {
        $this->initRepo();
        $this->fakeAgents([
            'review' => ["VERDICT: CHANGES\n- x", "VERDICT: CHANGES\n- x", 'VERDICT: PASS'],
            'diagnose' => ["The code meets the story; the reviewer expects a field the story never asked for.\nCAUSE: TEST"],
        ], realGit: true);

        $id = $this->bugfix();

        $this->assertSame(['implement', 'review', 'implement', 'review', 'diagnose', 'review'], array_slice($this->steps($id), 0, 6));
        $review = WorkRequest::find($id)->runs()->where('step', 'review')->orderBy('id')->get()[2];
        $this->assertStringContainsString('the check itself is wrong', $review->prompt);
        $this->assertStringContainsString('never asked for', $review->prompt);
        $this->assertNotSame(RequestStatus::Paused, WorkRequest::find($id)->status);
    }

    public function test_a_cause_outside_the_code_pauses_for_you_and_continue_runs_the_check_again(): void
    {
        $this->initRepo();
        $this->fakeAgents([
            'review' => ["VERDICT: CHANGES\n- x", "VERDICT: CHANGES\n- x", 'VERDICT: PASS'],
            'diagnose' => ["The app at the project address still serves the old build.\nRun `docker compose up -d --build`.\nCAUSE: ENVIRONMENT"],
        ], realGit: true);

        $id = $this->bugfix();

        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Paused, $request->status);
        $this->assertSame('needs_you', $request->stateValue('hold.why'));
        $this->assertSame('review', $request->pending_step);
        $this->assertStringContainsString('docker compose up -d --build', $request->summary);

        $this->postJson("/api/projects/{$this->project->id}/chat", ['text' => 'continue'])->assertOk()->assertJsonPath('data.kind', 'continued');
        $this->assertSame(['implement', 'review', 'implement', 'review', 'diagnose', 'review'], array_slice($this->steps($id), 0, 6));
        $this->assertSame(0, WorkRequest::find($id)->stateValue('loops.implement'));
    }

    public function test_an_engine_you_picked_is_kept_and_the_fix_still_goes_deep(): void
    {
        $this->initRepo();
        $round = 0;
        $this->fakeAgents(['review' => ["VERDICT: CHANGES\n- a", "VERDICT: CHANGES\n- b", 'VERDICT: PASS']], function (string $step) use (&$round) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar".$round++."';\n");
            }
        }, realGit: true);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'The title field is required error', 'type' => 'bugfix', 'phases' => ['implement', 'review'], 'engine_mode' => 'codex'])
            ->assertCreated()->json('data.id');

        $implements = WorkRequest::find($id)->runs()->where('step', 'implement')->orderBy('id')->get();
        $this->assertSame(['codex', 'codex', 'codex'], $implements->pluck('engine')->all());
        $this->assertSame('deep', $implements[2]->tier);
    }

    public function test_a_wrong_spec_goes_back_to_its_author_then_the_developer_builds_to_it(): void
    {
        $this->initRepo();
        $this->fakeAgents([
            'implement' => ['Failing test added.', 'Fixed.', 'Fixed again.', 'Built to the corrected spec.'],
            'review' => ["VERDICT: CHANGES\n- x", "VERDICT: CHANGES\n- x", 'VERDICT: PASS'],
            'diagnose' => ["The spec asks for a 422 and a redirect on the same request.\nCAUSE: REQUIREMENT"],
            'refine' => ["# Spec\nReturn 422 with the error; no redirect."],
        ], realGit: true);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'The title field is required error', 'type' => 'bugfix', 'phases' => ['reproduce', 'implement', 'review']])
            ->assertCreated()->json('data.id');
        $this->approve('plan');

        // QA wrote the spec in this bugfix, so QA corrects it; then fresh rounds for the developer.
        $this->assertSame(['reproduce', 'implement', 'review', 'implement', 'review', 'diagnose', 'refine', 'implement', 'review'], array_slice($this->steps($id), 0, 9));
        $request = WorkRequest::find($id);
        $this->assertSame('qa', $request->runs()->where('step', 'refine')->sole()->agent->key);
        $this->assertStringContainsString('no redirect', File::get($this->dir."/.aiw/runs/$id/tech-spec.md"));
        $this->assertStringContainsString('Build to the corrected version', $request->runs()->where('step', 'implement')->orderBy('id')->get()[2]->prompt);
        $this->assertTrue($request->stateValue('refined.implement'));
        $this->assertNotSame(RequestStatus::Paused, $request->status);
    }

    public function test_a_wrong_requirement_nobody_in_the_run_wrote_goes_to_you(): void
    {
        $this->initRepo();
        $this->fakeAgents([
            'review' => ["VERDICT: CHANGES\n- x", "VERDICT: CHANGES\n- x"],
            'diagnose' => ["The request contradicts itself.\nCAUSE: REQUIREMENT"],
        ], realGit: true);

        $id = $this->bugfix();

        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Paused, $request->status);
        $this->assertSame('needs_you', $request->stateValue('hold.why'));
        $this->assertStringContainsString('the requirement itself looks wrong', $request->summary);
        $this->assertSame(0, $request->runs()->where('step', 'refine')->count());
    }

    public function test_a_wrong_story_is_corrected_by_the_analyst_and_keeps_its_front_matter(): void
    {
        $this->fakeAgents([
            'review' => array_fill(0, 3, 'VERDICT: CHANGES - x'),
            'diagnose' => ["Story 1 asks for a button on a page that does not exist.\nCAUSE: REQUIREMENT"],
            'refine' => ["## Story 1: Add export button\nGiven the orders list... Security: no"],
        ]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Add CSV export of orders', 'type' => 'feature'])->json('data.id');
        $this->approve('plan');
        $this->approve('architecture');

        $this->assertSame(['implement', 'review', 'implement', 'review', 'implement', 'review', 'diagnose', 'refine', 'implement', 'review'], array_slice($this->steps($id), 2, 10));
        $this->assertSame('ba', WorkRequest::find($id)->runs()->where('step', 'refine')->sole()->agent->key);
        $story = File::get($this->dir."/.aiw/runs/$id/stories/01-add-export-button.md");
        $this->assertStringStartsWith('---', $story);
        $this->assertStringContainsString('security: no', $story);
        $this->assertStringContainsString('Given the orders list', $story);
    }

    public function test_every_build_is_lean_and_secure_and_reviews_block_only_on_what_matters(): void
    {
        $this->fakeAgents();
        $id = $this->bugfix();

        $runs = WorkRequest::find($id)->runs();
        $build = (clone $runs)->where('step', 'implement')->first()->prompt;
        $this->assertStringContainsString('## Build rules', $build);
        $this->assertStringContainsString('smallest change', $build);
        $this->assertStringContainsString('bound parameters', $build);
        $review = (clone $runs)->where('step', 'review')->first()->prompt;
        $this->assertStringContainsString('## Review rules', $review);
        $this->assertStringContainsString('Suggestions alone are a PASS', $review);
    }
}
