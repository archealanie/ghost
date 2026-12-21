<?php

namespace Tests\Support;

use App\Models\Approval;
use App\Models\Project;
use App\Models\WorkRequest;
use Database\Seeders\AgentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/** A project folder in /tmp, seeded agents, and fake CLIs that answer per workflow step. */
abstract class WorkflowTestCase extends TestCase
{
    use RefreshDatabase;

    protected Project $project;

    protected string $dir;

    /** @var list<array{bin: string, cmd: array, env: array}> */
    protected array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AgentSeeder::class);
        config(['ghost.engines.gemini.enabled' => false, 'ghost.engines.openai.enabled' => false]);

        $this->dir = sys_get_temp_dir().'/ghost-wf-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/.aiw/runs');
        File::put($this->dir.'/.aiw/project-context.md', '# ctx');
        config(['ghost.skill_library' => $this->dir.'-skills']); // never your real skills
        $this->project = Project::create(['name' => 'demo', 'path' => $this->dir, 'kind' => 'brownfield']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory($this->dir.'-skills');
        parent::tearDown();
    }

    /**
     * Each step id gets a queue of outputs; the step is found from the prompt's task line.
     * $sideEffect(step, bin, cmd) runs before the fake CLI answers (e.g. to edit files like an agent).
     * With $realGit, git commands run for real in the project folder; otherwise they print nothing.
     *
     * @param  array<string, list<string>>  $outputs
     */
    /** @param  callable|null  $stream  (step, bin) => raw CLI output of a failed call, [output, exit code], or null for a successful stream */
    protected function fakeAgents(array $outputs = [], ?callable $sideEffect = null, bool $realGit = false, ?callable $stream = null): void
    {
        $defaults = [
            'spec' => 'Spec: edit app/Foo.php. SECURITY: no COMPLEXITY: low',
            'review' => 'VERDICT: PASS',
            'test' => 'TESTS: PASS',
            'docs' => "Changelog: renamed.\n\n## Lessons\n- Keep labels in lang files\n- Run pint before commit\n\n## Branch\n`chore/rename-foo-label`\n\n## Commit message\nchore: rename the Foo label to Bar\n\n## PR title\nRename the Foo label\n\n## PR body\nRenames the label.",
            'handoff' => "## Branch\nfix/from-writer\n\n## Commit message\nfix: from writer\n\n## PR title\nFrom writer\n\n## PR body\nBody.",
            'brief' => "# Brief\n## Story 1: Add export button\nGiven... Security: no\n## Story 2: Export API\nGiven... Security: yes\nCOMPLEXITY: low",
            'architecture' => "# Export endpoint\nContext... Decision... Consequences...",
            'index' => "# project-context.md\nLaravel app.\n# architecture.md\nMVC.\n# standards.md\nPSR-12.",
        ];

        Process::fake(function (PendingProcess $process) use (&$outputs, $defaults, $sideEffect, $realGit, $stream) {
            $cmd = FakeCli::unwrap((array) $process->command);
            $bin = $cmd[0] ?? '';
            $this->calls[] = ['bin' => $bin, 'cmd' => $cmd, 'env' => $process->environment];

            if ($bin === 'git') {
                if (! $realGit) {
                    return Process::result('');
                }
                $git = new SymfonyProcess($cmd, $process->path);
                $git->run();

                return Process::result($git->getOutput(), $git->getErrorOutput(), $git->getExitCode());
            }

            $prompt = $bin === 'claude' ? ($cmd[2] ?? '') : (string) end($cmd);
            $step = $this->stepFromPrompt($prompt);
            if ($sideEffect) {
                $sideEffect($step, $bin, $cmd);
            }
            if ($stream && ($raw = $stream($step, $bin)) !== null) {
                return is_array($raw) ? Process::result($raw[0], '', $raw[1]) : Process::result($raw, '', 1);
            }
            $outputs[$step] ??= [];
            $text = array_shift($outputs[$step]) ?? $defaults[$step] ?? "Done with $step.";

            return Process::result(match ($bin) {
                'claude' => FakeCli::claudeStream($text),
                'codex' => FakeCli::codexStream($text),
                default => '',
            });
        });
    }

    /** A real repo on main with one commit (app/Foo.php and the .aiw/ seed files). */
    protected function initRepo(): void
    {
        File::ensureDirectoryExists($this->dir.'/app');
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Foo';\n");
        $this->realGit(['init', '-q', '-b', 'main']);
        $this->realGit(['add', '-A']);
        $this->realGit(['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'init']);
    }

    /** Runs /usr/bin/git in the project folder, outside the Process fake. */
    protected function realGit(array $args, array $env = []): string
    {
        $git = new SymfonyProcess(['git', ...$args], $this->dir, $env ?: null);
        $git->mustRun();

        return trim($git->getOutput());
    }

    /** @return list<array{bin: string, cmd: array}> git commands Ghost ran */
    protected function gitCalls(): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['bin'] === 'git'));
    }

    protected function stepFromPrompt(string $prompt): string
    {
        return match (true) {
            str_contains($prompt, 'Find the real cause; do not fix it yourself') => 'diagnose',
            str_contains($prompt, 'You wrote this requirement') => 'refine',
            str_contains($prompt, 'Suggest git text') => 'handoff',
            str_contains($prompt, 'one-page tech spec') => 'spec',
            str_contains($prompt, 'feature brief') => 'brief',
            str_contains($prompt, 'architecture delta') => 'architecture',
            str_contains($prompt, 'Document this existing project') => 'index',
            str_contains($prompt, 'Review ') => 'review',
            str_contains($prompt, 'TESTS: PASS') => 'test',
            str_contains($prompt, 'OWASP') => 'security',
            str_contains($prompt, 'changelog') => 'docs',
            default => 'implement',
        };
    }

    protected function steps(int $id): array
    {
        return WorkRequest::find($id)->runs()->orderBy('id')->pluck('step')->all();
    }

    protected function approve(string $kind, bool $approved = true, ?string $feedback = null): void
    {
        $approval = Approval::where('kind', $kind)->where('status', 'pending')->latest('id')->firstOrFail();
        $this->postJson("/api/approvals/{$approval->id}/decision", array_filter(['approved' => $approved, 'feedback' => $feedback], fn ($v) => $v !== null))->assertOk();
    }
}
