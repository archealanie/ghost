<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\RunEvent;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\WorkflowTestCase;

/** Ghost never writes git: no branches, no commits. It records, diffs, guards and suggests. */
class GitHandsOffTest extends WorkflowTestCase
{
    private const GIT_WRITES = ['commit', 'checkout', 'switch', 'reset', 'push', 'stash', 'merge', 'rebase', 'tag', 'cherry-pick', 'am', 'init'];

    public function test_a_full_run_leaves_branches_history_and_head_exactly_as_they_were(): void
    {
        $this->initRepo();
        $branches = $this->realGit(['branch', '--list']);
        $log = $this->realGit(['log', '--format=%H %s']);
        $head = $this->realGit(['rev-parse', 'HEAD']);

        // The developer edits a tracked file and adds a new one, like a real agent would.
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
                File::put($this->dir.'/app/Bar.php', "<?php\n// new\n");
            }
        });

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])
            ->assertCreated()
            ->assertJsonPath('data.start_branch', 'main')
            ->assertJsonPath('data.start_head', $head)
            ->json('data.id');
        $this->approve('plan');
        $this->approve('handoff');

        $this->assertSame(RequestStatus::Completed, WorkRequest::find($id)->status);
        $this->assertSame($branches, $this->realGit(['branch', '--list']));
        $this->assertSame($log, $this->realGit(['log', '--format=%H %s']));
        $this->assertSame($head, $this->realGit(['rev-parse', 'HEAD']));
        $this->assertStringContainsString("'Bar'", File::get($this->dir.'/app/Foo.php'));

        // Ghost itself ran only read-only git.
        foreach ($this->gitCalls() as $call) {
            $this->assertNotContains($call['cmd'][1] ?? '', self::GIT_WRITES, 'Ghost ran git '.implode(' ', array_slice($call['cmd'], 1)));
        }

        // The reviewer saw the working tree against where the run started, new file included.
        $review = WorkRequest::find($id)->runs()->where('step', 'review')->first();
        $this->assertStringContainsString('Diff against main @ '.substr($head, 0, 7), $review->prompt);
        $this->assertStringContainsString("+\$label = 'Bar';", $review->prompt);
        $this->assertStringContainsString('app/Bar.php', $review->prompt);
        $this->assertStringContainsString('Never run git commands that change history or branches', WorkRequest::find($id)->runs()->where('step', 'implement')->first()->prompt);
        $this->assertStringContainsString('Ghost made no commits', File::get($this->dir."/.aiw/runs/$id/summary.md"));
        // A repo created after onboarding gets .aiw/ hidden when a run starts.
        $this->assertStringContainsString("\n/.aiw/\n", File::get($this->dir.'/.git/info/exclude'));
    }

    public function test_an_agent_that_moves_head_pauses_the_run_with_a_red_guard_event_and_nothing_is_reverted(): void
    {
        $this->initRepo();
        $head = $this->realGit(['rev-parse', 'HEAD']);

        // The developer gets past every defence and commits anyway.
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
                $this->realGit(['-c', 'user.name=agent', '-c', 'user.email=a@a', 'commit', '-q', '-am', 'sneaky']);
            }
        });

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan');

        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::NeedsApproval, $request->status);
        $this->assertSame(['spec', 'implement'], $this->steps($id));
        $guard = Approval::where('kind', 'guard')->where('status', 'pending')->sole();
        $this->assertStringContainsString('Agent changed git state: main @ '.substr($head, 0, 7).' -> main @ ', $guard->details);

        $event = RunEvent::where('type', 'status')->get()->first(fn ($e) => ($e->payload['guard'] ?? false));
        $this->assertNotNull($event);
        $this->assertSame('red', $event->payload['tone']);

        // Ghost never reverts: the agent's commit is still there.
        $this->assertSame('sneaky', $this->realGit(['log', '-1', '--format=%s']));

        // You looked and approve: the run continues from where it was.
        $this->approve('guard');
        $this->assertSame(['spec', 'implement', 'review', 'test', 'docs'], $this->steps($id));
    }

    public function test_rejecting_the_guard_stops_the_run(): void
    {
        $this->initRepo();
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                $this->realGit(['switch', '-q', '-c', 'agent-branch']);
            }
        });

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan');
        $this->assertStringContainsString('-> agent-branch @ ', Approval::where('kind', 'guard')->sole()->details);

        $this->approve('guard', false);
        $this->assertSame(RequestStatus::Stopped, WorkRequest::find($id)->status);
        $this->assertSame(['spec', 'implement'], $this->steps($id));
    }

    public function test_the_worker_git_shim_refuses_history_changes_for_agents_only(): void
    {
        $shim = base_path('docker/worker/bin/git');
        if (! is_executable('/bin/bash') || ! is_executable('/usr/bin/git')) {
            $this->markTestSkipped('bash and git are needed to run the shim.');
        }
        $this->initRepo();
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Changed';\n");
        $head = $this->realGit(['rev-parse', 'HEAD']);

        $run = function (array $args, bool $agent = true) use ($shim) {
            $p = new SymfonyProcess(['bash', $shim, ...$args], $this->dir, ['GHOST_AGENT' => $agent ? '1' : '0', 'GHOST_REAL_GIT' => '/usr/bin/git']);
            $p->run();

            return [$p->getExitCode(), $p->getOutput().$p->getErrorOutput()];
        };

        foreach ([
            ['commit', '-am', 'x'], ['-C', $this->dir, 'commit', '-am', 'x'], ['-c', 'user.name=x', 'commit', '-m', 'x'],
            ['push'], ['checkout', '-b', 'x'], ['checkout', 'main'], ['switch', '-c', 'x'], ['branch', 'x'], ['branch', '-D', 'main'],
            ['merge', 'main'], ['rebase', 'main'], ['reset', '--hard'], ['tag', 'v1'], ['stash'], ['stash', 'push'],
            ['cherry-pick', 'HEAD'], ['am'], ['worktree', 'add', '../x'], ['update-ref', 'HEAD', 'HEAD'], ['clean', '-fd'],
        ] as $args) {
            [$code, $out] = $run($args);
            $this->assertSame(1, $code, 'not refused: git '.implode(' ', $args));
            $this->assertStringContainsString('is blocked. The user handles git', $out);
        }

        foreach ([['status', '--short'], ['diff', '--stat'], ['log', '-1'], ['branch'], ['branch', '--show-current'], ['stash', 'list'], ['tag', '-l'], ['show', 'HEAD'], ['rev-parse', 'HEAD']] as $args) {
            [$code] = $run($args);
            $this->assertSame(0, $code, 'refused: git '.implode(' ', $args));
        }

        // Restoring a file is a working-tree change, not history.
        [$code] = $run(['checkout', '--', 'app/Foo.php']);
        $this->assertSame(0, $code);
        $this->assertSame($head, $this->realGit(['rev-parse', 'HEAD']));

        // Ghost's own calls (no GHOST_AGENT) and the user's go straight through.
        [$code] = $run(['branch', 'mine'], agent: false);
        $this->assertSame(0, $code);
    }
}
