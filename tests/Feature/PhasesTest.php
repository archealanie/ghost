<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** You pick which phases run; skipped phases are skipped, not faked. */
class PhasesTest extends WorkflowTestCase
{
    public function test_review_only_runs_just_the_reviewer_on_the_working_tree_diff(): void
    {
        $this->initRepo();
        // Your own uncommitted work.
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Mine';\n");
        $this->fakeAgents(realGit: true);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Review my label change', 'type' => 'adjustment', 'phases' => ['review']])
            ->assertCreated()->assertJsonPath('data.phases', ['review'])->json('data.id');

        $request = WorkRequest::find($id);
        $this->assertSame(['review'], $this->steps($id));
        $this->assertSame(['reviewer'], $request->runs()->with('agent')->get()->pluck('agent.key')->all());
        $this->assertStringContainsString("+\$label = 'Mine';", $request->runs()->first()->prompt);

        // Ends at the handoff card, with default suggestions (no extra agent run for them).
        $handoff = Approval::where('kind', 'handoff')->where('status', 'pending')->sole();
        $this->assertSame('PASS', explode(': ', $handoff->payload['verdicts'][0]['result'])[1]);
        $this->assertStringContainsString('app/Foo.php', $handoff->payload['diff_stat']);
        $this->assertSame('chore/review-my-label-change', $handoff->payload['suggestions']['branch']);
    }

    public function test_changes_verdict_without_implement_ends_at_the_handoff_card_with_the_findings(): void
    {
        $this->fakeAgents(['review' => ['VERDICT: CHANGES - missing null check in Foo']]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Review the Foo change', 'type' => 'adjustment', 'phases' => ['review']])->json('data.id');

        $this->assertSame(['review'], $this->steps($id));
        $handoff = Approval::where('kind', 'handoff')->where('status', 'pending')->sole();
        $this->assertStringContainsString('missing null check', $handoff->payload['findings'][0]['text']);
        $this->assertFalse($handoff->payload['verdicts'][0]['ok']);
        $this->assertSame(RequestStatus::NeedsApproval, WorkRequest::find($id)->status);
    }

    public function test_just_implement_uses_the_request_as_the_spec_and_asks_the_writer_for_git_text(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix the checkout total rounding', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');

        // Implement, then one fast writer call for suggestions because docs was not picked.
        $this->assertSame(['implement', 'handoff'], $this->steps($id));
        $implement = WorkRequest::find($id)->runs()->where('step', 'implement')->first();
        $this->assertStringContainsString('no spec was written in this run: treat this as the spec', $implement->prompt);
        $this->assertStringContainsString('Fix the checkout total rounding', $implement->prompt);
        $writer = WorkRequest::find($id)->runs()->where('step', 'handoff')->first();
        $this->assertSame('writer', $writer->agent->key);
        $this->assertSame('fast', $writer->tier);

        $this->assertSame('fix/from-writer', Approval::where('kind', 'handoff')->sole()->payload['suggestions']['branch']);
    }

    public function test_no_writer_call_when_suggestions_are_off(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix the checkout total rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->json('data.id');

        $this->assertSame(['implement'], $this->steps($id));
        // You said you will not commit through Ghost: no git text and no card; the run just finishes.
        $this->assertSame(0, Approval::where('kind', 'handoff')->count());
        $this->assertSame('completed', WorkRequest::find($id)->status->value);
    }

    public function test_feature_with_only_implement_and_review_skips_planning(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Add CSV export of orders', 'type' => 'feature', 'phases' => ['review', 'implement']])
            ->assertJsonPath('data.phases', ['implement', 'review'])->json('data.id');

        $this->assertSame(['implement', 'review', 'handoff'], $this->steps($id));
    }

    public function test_unknown_phases_and_bad_diff_base_are_rejected(): void
    {
        $this->fakeAgents();

        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phases' => ['deploy']])
            ->assertStatus(422)->assertJsonValidationErrors('phases');
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'diff_base' => '--output=/tmp/x'])
            ->assertStatus(422)->assertJsonValidationErrors('diff_base');
        $this->assertSame(0, WorkRequest::count());
    }

    public function test_review_diffs_against_the_base_you_typed(): void
    {
        $this->initRepo();
        $base = $this->realGit(['rev-parse', 'HEAD']);
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Committed';\n");
        $this->realGit(['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-am', 'my commit']);
        $this->fakeAgents(realGit: true);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Review my last commit', 'type' => 'adjustment', 'phases' => ['review'], 'diff_base' => $base])
            ->assertCreated()->json('data.id');

        $prompt = WorkRequest::find($id)->runs()->first()->prompt;
        $this->assertStringContainsString("Diff against $base", $prompt);
        $this->assertStringContainsString("+\$label = 'Committed';", $prompt);
    }

    public function test_the_choice_is_remembered_per_project_and_preview_shows_it(): void
    {
        $this->fakeAgents();

        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phases' => ['implement', 'review'], 'phase_preset' => 'implement_review'])->assertCreated();
        $this->assertSame(['preset' => 'implement_review', 'steps' => ['implement', 'review']], Project::find($this->project->id)->default_phases);

        WorkRequest::query()->update(['status' => RequestStatus::Completed]);
        $steps = $this->postJson("/api/projects/{$this->project->id}/preview", ['body' => 'Rename the Bar label', 'type' => 'adjustment'])
            ->assertOk()
            ->assertJsonPath('data.default_phases.preset', 'implement_review')
            ->json('data.steps');
        $this->assertSame(['implement', 'review'], collect($steps)->where('selected', true)->pluck('id')->all());

        $presets = $this->postJson("/api/projects/{$this->project->id}/preview", ['body' => 'x', 'type' => 'adjustment', 'phases' => null])->json('data.presets');
        $this->assertSame(['full', 'quick', 'plan', 'implement', 'implement_review', 'review', 'test'], array_column($presets, 'key'));
        $this->assertSame(['spec'], collect($presets)->firstWhere('key', 'plan')['steps']);

        // Settings: set the project default directly.
        $this->patchJson("/api/projects/{$this->project->id}", ['default_phases' => ['preset' => 'review', 'steps' => ['review']]])
            ->assertOk()->assertJsonPath('data.default_phases.preset', 'review');
    }

    public function test_a_preset_alone_is_narrowed_to_the_classified_workflow(): void
    {
        $this->fakeAgents();

        // "Just implement" = implement + scaffold; an adjustment has only implement.
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phase_preset' => 'implement'])
            ->assertCreated()->assertJsonPath('data.phases', ['implement'])->json('data.id');
        $this->assertSame(['preset' => 'implement', 'steps' => null], Project::find($this->project->id)->default_phases);

        WorkRequest::query()->update(['status' => RequestStatus::Completed]);
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phase_preset' => 'full'])
            ->assertCreated()->assertJsonPath('data.phases', null);

        WorkRequest::query()->update(['status' => RequestStatus::Completed]);
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phase_preset' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('phase_preset');
    }
}
