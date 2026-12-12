<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\Learning;
use App\Models\Project;
use App\Models\WorkRequest;
use Database\Seeders\AgentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeCli;
use Tests\TestCase;

class WorkflowRunnerTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private string $dir;

    /** @var list<array{bin: string, cmd: array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AgentSeeder::class);
        config(['ghost.engines.gemini.enabled' => false, 'ghost.engines.openai.enabled' => false]);

        $this->dir = sys_get_temp_dir().'/ghost-wf-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/.aiw/runs');
        File::put($this->dir.'/.aiw/project-context.md', '# ctx');
        $this->project = Project::create(['name' => 'demo', 'path' => $this->dir, 'kind' => 'brownfield']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * Each step id gets a queue of outputs; the step is found from the prompt's task line.
     *
     * @param  array<string, list<string>>  $outputs
     */
    private function fakeAgents(array $outputs = []): void
    {
        $defaults = [
            'spec' => 'Spec: edit app/Foo.php. SECURITY: no COMPLEXITY: low',
            'review' => 'VERDICT: PASS',
            'test' => 'TESTS: PASS',
            'docs' => "Changelog: renamed.\n\n## Lessons\n- Keep labels in lang files\n- Run pint before commit",
            'brief' => "# Brief\n## Story 1: Add export button\nGiven... Security: no\n## Story 2: Export API\nGiven... Security: yes\nCOMPLEXITY: low",
            'architecture' => "# Export endpoint\nContext... Decision... Consequences...",
            'index' => "# project-context.md\nLaravel app.\n# architecture.md\nMVC.\n# standards.md\nPSR-12.",
        ];

        FakeCli::fake(function (string $bin, array $cmd) use (&$outputs, $defaults) {
            $this->calls[] = ['bin' => $bin, 'cmd' => $cmd];
            $prompt = $bin === 'claude' ? ($cmd[2] ?? '') : (string) end($cmd);
            $step = $this->stepFromPrompt($prompt);
            $outputs[$step] ??= [];
            $text = array_shift($outputs[$step]) ?? $defaults[$step] ?? "Done with $step.";

            return match ($bin) {
                'claude' => FakeCli::claudeStream($text),
                'codex' => FakeCli::codexStream($text),
                default => '',
            };
        });
    }

    private function stepFromPrompt(string $prompt): string
    {
        return match (true) {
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

    private function steps(int $id): array
    {
        return WorkRequest::find($id)->runs()->orderBy('id')->pluck('step')->all();
    }

    private function approve(string $kind, bool $approved = true, ?string $feedback = null): void
    {
        $approval = Approval::where('kind', $kind)->where('status', 'pending')->latest('id')->firstOrFail();
        $this->postJson("/api/approvals/{$approval->id}/decision", array_filter(['approved' => $approved, 'feedback' => $feedback], fn ($v) => $v !== null))->assertOk();
    }

    public function test_adjustment_runs_every_step_with_plan_and_final_gates(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar', 'type' => 'adjustment'])
            ->assertCreated()->assertJsonPath('data.type', 'adjustment')->json('data.id');

        $this->assertSame(RequestStatus::NeedsApproval, WorkRequest::find($id)->status);
        $this->assertSame(['spec'], $this->steps($id));
        $this->assertFileExists($this->dir."/.aiw/runs/$id/tech-spec.md");

        $this->approve('plan');
        $this->assertSame(['spec', 'implement', 'review', 'test', 'docs'], $this->steps($id));

        // Reviewer runs on another vendor than the developer.
        $engines = WorkRequest::find($id)->runs()->orderBy('id')->pluck('engine', 'step');
        $this->assertNotSame($engines['implement'], $engines['review']);

        $this->approve('final');
        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Completed, $request->status);
        $this->assertFileExists($this->dir."/.aiw/runs/$id/summary.md");
        $this->assertSame(2, Learning::where('status', 'pending')->count());
    }

    public function test_review_changes_loop_back_and_are_capped_then_ask(): void
    {
        $this->fakeAgents(['review' => array_fill(0, 6, 'VERDICT: CHANGES - missing null check')]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan');

        $runs = WorkRequest::find($id)->runs();
        // 1 first attempt + 3 fix rounds, then Ghost stops and asks.
        $this->assertSame(4, (clone $runs)->where('step', 'implement')->count());
        $this->assertSame(1, Approval::where('kind', 'loop')->where('status', 'pending')->count());

        // Reject without feedback = continue without fixing.
        $this->approve('loop', false);
        $this->assertContains('test', $this->steps($id));
    }

    public function test_review_gate_asks_before_sending_findings_back(): void
    {
        $this->fakeAgents(['review' => ['VERDICT: CHANGES - typo', 'VERDICT: PASS']]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", [
            'body' => 'Rename the Foo label', 'type' => 'adjustment', 'gates' => ['review' => true],
        ])->json('data.id');
        $this->approve('plan');

        $this->assertSame(['spec', 'implement', 'review'], $this->steps($id));
        $this->approve('review');
        $this->assertSame(['spec', 'implement', 'review', 'implement', 'review', 'test', 'docs'], $this->steps($id));
    }

    public function test_rejected_plan_with_feedback_reruns_the_step(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Change the header color', 'type' => 'adjustment'])->json('data.id');
        $this->approve('plan', false, 'Use the brand blue');

        $runs = WorkRequest::find($id)->runs()->where('step', 'spec')->orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertStringContainsString('Use the brand blue', $runs[1]->prompt);
    }

    public function test_feature_splits_stories_and_loops_per_story(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Add CSV export of orders', 'type' => 'feature'])->json('data.id');
        $this->approve('plan');
        $this->assertFileExists($this->dir."/.aiw/runs/$id/stories/01-add-export-button.md");
        $this->approve('architecture');
        $this->assertCount(1, File::glob($this->dir.'/.aiw/adr/*.md'));

        $steps = $this->steps($id);
        // Story 1 has no security work; story 2 does.
        $this->assertSame(['brief', 'architecture', 'implement', 'review', 'test', 'implement', 'review', 'test', 'security', 'docs'], $steps);
        $this->assertSame([1, 2], WorkRequest::find($id)->runs()->where('step', 'implement')->orderBy('id')->pluck('story')->all());
        $this->assertSame('frontend', WorkRequest::find($id)->runs()->where('step', 'implement')->orderBy('id')->first()->agent->key);
    }

    public function test_pause_takes_effect_after_the_current_step_and_resume_continues(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment'])->json('data.id');
        $this->postJson("/api/requests/$id/pause")->assertOk()->assertJsonPath('data.pause_requested', true);
        $this->approve('plan');

        $this->assertSame(RequestStatus::Paused, WorkRequest::find($id)->status);
        $this->assertSame(['spec'], $this->steps($id));

        $this->postJson("/api/requests/$id/message", ['text' => 'Also update the docs'])->assertOk();
        $this->postJson("/api/requests/$id/resume")->assertOk();

        $implement = WorkRequest::find($id)->runs()->where('step', 'implement')->first();
        $this->assertStringContainsString('Also update the docs', $implement->prompt);
    }

    public function test_stop_ends_the_run(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment'])->json('data.id');
        $this->postJson("/api/requests/$id/stop")->assertOk()->assertJsonPath('data.status', 'stopped');
        $this->assertSame(0, Approval::where('status', 'pending')->count());
        $this->postJson("/api/requests/$id/stop")->assertStatus(409);
    }

    public function test_switch_engine_pins_later_steps(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment'])->json('data.id');
        $this->postJson("/api/requests/$id/switch", ['engine' => 'codex'])->assertOk();
        $this->approve('plan');

        $this->assertSame('codex', WorkRequest::find($id)->runs()->where('step', 'implement')->value('engine'));
    }

    public function test_budget_gate_stops_and_raises(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'budget_tokens' => 10000])->json('data.id');
        WorkRequest::find($id)->runs()->update(['tokens_in' => 20000]);
        $this->approve('plan');

        $this->assertSame(1, Approval::where('kind', 'budget')->count());
        $this->approve('budget');
        $this->assertSame(15000, WorkRequest::find($id)->budget_tokens);
    }

    public function test_classifier_picks_the_workflow(): void
    {
        $this->fakeAgents();

        $this->postJson("/api/projects/{$this->project->id}/preview", ['body' => 'Checkout crashes with a 500 when the cart is empty'])
            ->assertOk()->assertJsonPath('data.type', 'bugfix');
        $this->postJson("/api/projects/{$this->project->id}/preview", ['body' => 'Add a full reporting module with charts per product category, filters by date range and CSV export for managers'])
            ->assertOk()->assertJsonPath('data.type', 'feature')
            ->assertJsonPath('data.steps.0.engine', 'claude');
    }

    public function test_learning_approval_writes_learnings_md(): void
    {
        File::put($this->dir.'/.aiw/learnings.md', "# Learnings\n");
        $learning = $this->project->learnings()->create(['text' => 'Use form requests', 'status' => 'pending']);

        $this->postJson("/api/learnings/{$learning->id}/decision", ['approved' => true])->assertOk();

        $this->assertStringContainsString('- Use form requests', File::get($this->dir.'/.aiw/learnings.md'));
        $this->getJson("/api/projects/{$this->project->id}/memory")->assertOk()->assertJsonPath('data.learnings.0.status', 'approved');
        $this->getJson("/api/projects/{$this->project->id}/memory/file?path=../../etc/passwd")->assertNotFound();
    }

    public function test_onboarding_a_brownfield_folder_indexes_and_writes_memory(): void
    {
        $this->fakeAgents();
        $root = sys_get_temp_dir().'/ghost-root-'.uniqid();
        File::ensureDirectoryExists("$root/shop/app/Models");
        File::put("$root/shop/composer.json", json_encode(['require' => ['laravel/framework' => '^13']]));
        File::put("$root/shop/app/Models/Order.php", "<?php\nclass Order {\n    public function total() {}\n}\n");
        File::put("$root/shop/README.md", '# shop');
        config(['ghost.projects_roots' => [$root]]);

        $id = $this->postJson('/api/projects', ['path' => "$root/shop"])->assertCreated()->json('data.id');

        $this->assertStringContainsString('class Order', File::get("$root/shop/.aiw/index/symbols.md"));
        $this->assertStringContainsString('Laravel app.', File::get("$root/shop/.aiw/project-context.md"));
        $this->assertStringContainsString('PSR-12', File::get("$root/shop/.aiw/standards.md"));
        $request = Project::find($id)->workRequests()->sole();
        $this->assertSame('onboarding', $request->type->value);
        $this->approve('final');
        $this->assertSame(RequestStatus::Completed, $request->fresh()->status);

        File::deleteDirectory($root);
    }
}
