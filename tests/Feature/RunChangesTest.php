<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/**
 * Your own uncommitted work and untracked files (CLAUDE.md, docs, skills) are not the run's changes:
 * Ghost snapshots the folder when a run starts and only lists, diffs, stages or offers to undo what changed after.
 */
class RunChangesTest extends WorkflowTestCase
{
    public function test_only_the_runs_own_changes_are_listed_reviewed_staged_and_undoable(): void
    {
        $this->initRepo();
        File::put($this->dir.'/app/Bar.php', "<?php\n\$bar = 1;\n");
        $this->realGit(['add', 'app/Bar.php']);
        $this->realGit(['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'bar']);

        // Yours, before the run: untracked notes and an uncommitted edit.
        File::put($this->dir.'/CLAUDE.md', "# my rules\n");
        File::ensureDirectoryExists($this->dir.'/docs');
        File::put($this->dir.'/docs/notes.md', "secret plans\n");
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Mine';\n");

        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Bar.php', "<?php\n\$bar = 2;\n");            // tracked, clean before: the run's
                File::put($this->dir.'/app/New.php', "<?php\n// new\n");                // new: the run's
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Mine2';\n");  // yours, changed again: mixed
            }
        });

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Bump bar', 'type' => 'adjustment', 'phases' => ['implement', 'review']])
            ->assertCreated()->json('data.id');

        $git = $this->getJson("/api/requests/$id/git")->assertOk()->json('data');
        $byPath = collect($git['changes'])->keyBy('path');
        $this->assertSame(['app/Bar.php', 'app/Foo.php', 'app/New.php'], $byPath->keys()->all());
        $this->assertSame(['modified', false], [$byPath['app/Bar.php']['kind'], $byPath['app/Bar.php']['mixed']]);
        $this->assertSame(['new', false], [$byPath['app/New.php']['kind'], $byPath['app/New.php']['mixed']]);
        $this->assertTrue($byPath['app/Foo.php']['mixed']);
        $this->assertSame(0, $git['commits_since']);

        // Undo touches only the run's files; never your notes, never the file you had edited.
        $this->assertSame([
            'git restore --staged --worktree -- app/Bar.php',
            'git clean -n -- app/New.php',
            'git clean -f -- app/New.php',
        ], array_column($git['undo'], 'command'));

        // The reviewer sees the run's changes, not your untracked notes.
        $prompt = WorkRequest::find($id)->runs()->where('step', 'review')->first()->prompt;
        $this->assertStringContainsString('app/New.php', $prompt);
        $this->assertStringNotContainsString('secret plans', $prompt);
        $this->assertStringNotContainsString('CLAUDE.md', $prompt);

        // The suggested `git add` stages the run's files only.
        $paths = Approval::where('kind', 'handoff')->sole()->payload['paths'];
        $this->assertEqualsCanonicalizing(['app/Bar.php', 'app/Foo.php', 'app/New.php'], $paths);
    }

    public function test_a_review_only_request_still_reviews_all_of_your_uncommitted_work(): void
    {
        $this->initRepo();
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Mine';\n");
        $this->fakeAgents(realGit: true);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Review my change', 'type' => 'adjustment', 'phases' => ['review']])->json('data.id');

        $this->assertStringContainsString("+\$label = 'Mine';", WorkRequest::find($id)->runs()->first()->prompt);
        $this->assertNull(Approval::where('kind', 'handoff')->sole()->payload['paths']);
    }
}
