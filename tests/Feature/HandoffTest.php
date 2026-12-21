<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\WorkRequest;
use App\Services\GitService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\Support\WorkflowTestCase;

/** The run ends with "Ready for you": Ghost suggests git text, you run git. */
class HandoffTest extends WorkflowTestCase
{
    public function test_full_cycle_ends_with_suggestions_from_the_writer(): void
    {
        $this->initRepo();
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
            }
        });

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan');

        // The docs step gave the suggestions, so no extra writer run.
        $this->assertSame(['spec', 'implement', 'review', 'test', 'docs'], $this->steps($id));

        $card = Approval::where('kind', 'handoff')->where('status', 'pending')->sole();
        $this->assertSame('Ready for you', $card->title);
        $this->assertSame('main', $card->payload['start_branch']);
        $this->assertStringContainsString('app/Foo.php', $card->payload['diff_stat']);
        $this->assertSame([
            'branch' => 'chore/rename-foo-label',
            'commit' => 'chore: rename the Foo label to Bar',
            'pr_title' => 'Rename the Foo label',
            'pr_body' => 'Renames the label.',
        ], $card->payload['suggestions']);
        $this->assertSame(['review', 'test'], array_column($card->payload['verdicts'], 'step'));

        $this->getJson("/api/projects/{$this->project->id}/dashboard")
            ->assertJsonPath('data.approvals.0.kind', 'handoff')
            ->assertJsonPath('data.approvals.0.payload.suggestions.branch', 'chore/rename-foo-label');

        $md = File::get($this->dir."/.aiw/runs/$id/handoff.md");
        $this->assertStringContainsString('git switch -c chore/rename-foo-label', $md);
        // Stages only what the run changed, never the rest of your folder.
        $this->assertStringContainsString("git add -- 'app/Foo.php' && git commit -m \"chore: rename the Foo label to Bar\"", $md);

        // Done closes the card; git is still yours.
        $this->approve('handoff');
        $this->assertSame(RequestStatus::Completed, WorkRequest::find($id)->status);
        $this->assertSame('main', $this->realGit(['branch', '--show-current']));
        $this->assertStringContainsString('M app/Foo.php', $this->realGit(['status', '--short']));
    }

    public function test_the_commit_command_uses_the_name_from_settings(): void
    {
        $this->patchJson('/api/settings', ['commit_name' => "Ana O'Neil", 'commit_email' => 'ana@example.com'])
            ->assertOk()
            ->assertJsonPath('data.values.commit_name', "Ana O'Neil");

        $this->initRepo();
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
            }
        });
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan');

        // Run the suggested commands as you would: the commit carries that name as author and committer.
        preg_match('/## Commands.*?```\n(.*?)\n```/s', File::get($this->dir."/.aiw/runs/$id/handoff.md"), $m);
        exec('cd '.escapeshellarg($this->dir).' && ('.$m[1].') 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame("Ana O'Neil <ana@example.com> | Ana O'Neil <ana@example.com>", $this->realGit(['log', '-1', '--format=%an <%ae> | %cn <%ce>']));

        // Empty brings your own git config back.
        $this->patchJson('/api/settings', ['commit_name' => '', 'commit_email' => ''])->assertOk()->assertJsonPath('data.values.commit_name', '');
        $this->assertSame('', config('ghost.commit_name'));
    }

    public function test_no_git_suggestions_when_you_will_not_commit(): void
    {
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'suggest_git' => false])->json('data.id');
        $this->approve('plan');

        $docs = WorkRequest::find($id)->runs()->where('step', 'docs')->sole();
        $this->assertStringContainsString('The user will not commit this', $docs->prompt);

        // No card to click through: the run finishes on its own.
        $this->assertSame(0, Approval::where('kind', 'handoff')->count());
        $this->assertSame(RequestStatus::Completed, WorkRequest::find($id)->status);
        $md = File::get($this->dir."/.aiw/runs/$id/handoff.md");
        $this->assertStringNotContainsString('git switch', $md);
        $this->assertStringNotContainsString('## Branch', $md);
    }

    public function test_the_git_choice_is_remembered_per_project(): void
    {
        $this->fakeAgents();
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->assertCreated();
        $this->assertFalse($this->project->fresh()->suggest_git);

        // The next request (e.g. from the chat bar, which sends no choice) follows the project.
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding again', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');
        $this->assertFalse(WorkRequest::find($id)->suggest_git);
        $this->assertSame(RequestStatus::Completed, WorkRequest::find($id)->status);

        // The Git pill (or the card's "Stop git suggestions") changes the project setting.
        $this->patchJson("/api/projects/{$this->project->id}", ['suggest_git' => true])->assertOk()->assertJsonPath('data.suggest_git', true);
    }

    public function test_request_changes_on_the_card_reruns_the_last_picked_edit_step(): void
    {
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement', 'review']])->json('data.id');

        $this->approve('handoff', false, 'Round half up, not down');

        $runs = WorkRequest::find($id)->runs()->where('step', 'implement')->orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertStringContainsString('Round half up', $runs[1]->prompt);
    }

    public function test_a_messy_writer_answer_is_cleaned_into_a_valid_branch_name(): void
    {
        $this->fakeAgents(['handoff' => ["## Branch\n`git switch -c Fix Rounding!!`\n\n## Commit message\n```\nfix: round half up\n```\n\n## PR title\n\"Fix rounding\"\n\n## PR body\nDetails.\n\n## Lessons\n- not part of the PR"]]);

        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement']])->assertCreated();

        $s = Approval::where('kind', 'handoff')->sole()->payload['suggestions'];
        $this->assertSame('Fix-Rounding', $s['branch']);
        $this->assertSame('fix: round half up', $s['commit']);
        $this->assertSame('Fix rounding', $s['pr_title']);
        $this->assertSame('Details.', $s['pr_body']);
    }

    public function test_there_is_no_api_route_that_runs_git_writes(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression('/\b(commit|push|merge|checkout|branch|rebase|reset)\b/i', $route->uri(), "route {$route->uri()} looks like a git write");
        }
        $this->assertFalse(method_exists(GitService::class, 'commitAll'));
        $this->assertFalse(method_exists(GitService::class, 'startBranch'));
    }
}
