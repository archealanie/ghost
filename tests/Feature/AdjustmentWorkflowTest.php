<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\Project;
use App\Models\WorkRequest;
use Database\Seeders\AgentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeCli;
use Tests\TestCase;

class AdjustmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private string $dir;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AgentSeeder::class);

        $this->dir = sys_get_temp_dir().'/ghost-wf-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/.aiw/runs');
        File::put($this->dir.'/.aiw/context.md', '# ctx');
        $this->project = Project::create(['name' => 'demo', 'path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @param array<string, list<string>> $script step-ish keyword => queued outputs */
    private function fakeAgents(array $reviewOutputs = ['VERDICT: PASS'], array $qaOutputs = ['TESTS: PASS']): void
    {
        FakeCli::fake(function (string $bin, array $cmd) use (&$reviewOutputs, &$qaOutputs) {
            $prompt = (string) end($cmd);
            $this->calls[] = $bin;

            return match (true) {
                $bin === 'git' => " app/Foo.php | 2 +-\n",
                $bin === 'claude' && in_array('plan', $cmd, true) => FakeCli::claudeStream('PLAN: edit app/Foo.php'),
                $bin === 'claude' => FakeCli::claudeStream('Changed app/Foo.php', [['type' => 'tool_use', 'name' => 'Edit', 'input' => ['file_path' => 'app/Foo.php']]]),
                $bin === 'codex' && str_contains($prompt, 'Review the uncommitted') => FakeCli::codexStream(array_shift($reviewOutputs) ?? 'VERDICT: PASS'),
                $bin === 'codex' => FakeCli::codexStream(array_shift($qaOutputs) ?? 'TESTS: PASS'),
                default => '',
            };
        });
    }

    public function test_full_adjustment_flow_with_two_approvals(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label to Bar'])
            ->assertCreated()->json('data.id');

        $request = WorkRequest::findOrFail($id);
        $this->assertSame(RequestStatus::NeedsApproval, $request->status);
        $plan = Approval::where('kind', 'plan')->sole();
        $this->assertStringContainsString('PLAN', $plan->details);

        $this->postJson("/api/approvals/{$plan->id}/decision", ['approved' => true])->assertOk();

        $request->refresh();
        $this->assertSame(RequestStatus::NeedsApproval, $request->status);
        $this->assertSame(['analyze', 'implement', 'review', 'test'], $request->runs()->orderBy('id')->pluck('step')->all());
        $this->assertSame(['architect', 'backend', 'reviewer', 'qa'], $request->runs()->orderBy('id')->with('agent')->get()->pluck('agent.key')->all());
        $this->assertSame(['claude', 'claude', 'codex', 'codex'], $request->runs()->orderBy('id')->pluck('engine')->all());

        $result = Approval::where('kind', 'result')->sole();
        $this->assertStringContainsString('app/Foo.php | 2', $result->details);

        $this->postJson("/api/approvals/{$result->id}/decision", ['approved' => true])->assertOk();

        $this->assertSame(RequestStatus::Completed, $request->fresh()->status);
        $this->assertCount(1, File::files($this->dir.'/.aiw/runs'));
        $this->assertGreaterThan(0, $request->runs()->first()->events()->count());
    }

    public function test_review_changes_loop_back_to_implement(): void
    {
        $this->fakeAgents(reviewOutputs: ['VERDICT: CHANGES - missing null check', 'VERDICT: PASS']);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix the total calculation'])->json('data.id');
        $this->postJson('/api/approvals/'.Approval::where('kind', 'plan')->sole()->id.'/decision', ['approved' => true]);

        $steps = WorkRequest::find($id)->runs()->orderBy('id')->pluck('step')->all();
        $this->assertSame(['analyze', 'implement', 'review', 'implement', 'review', 'test'], $steps);
    }

    public function test_fix_rounds_are_capped(): void
    {
        $this->fakeAgents(reviewOutputs: array_fill(0, 5, 'VERDICT: CHANGES'));

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix the total calculation'])->json('data.id');
        $this->postJson('/api/approvals/'.Approval::where('kind', 'plan')->sole()->id.'/decision', ['approved' => true]);

        $runs = WorkRequest::find($id)->runs();
        $this->assertSame(3, (clone $runs)->where('step', 'implement')->count());
        $this->assertSame(1, (clone $runs)->where('step', 'test')->count());
    }

    public function test_rejected_plan_with_feedback_replans(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Change the header color'])->json('data.id');
        $plan = Approval::where('kind', 'plan')->sole();

        $this->postJson("/api/approvals/{$plan->id}/decision", ['approved' => false, 'feedback' => 'Use the brand blue'])->assertOk();

        $runs = WorkRequest::find($id)->runs()->where('step', 'analyze')->orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertStringContainsString('Use the brand blue', $runs[1]->prompt);
        $this->assertSame(1, Approval::where('kind', 'plan')->where('status', 'pending')->count());
    }

    public function test_ui_requests_go_to_the_frontend_dev(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Make the save button green'])->json('data.id');
        $this->postJson('/api/approvals/'.Approval::where('kind', 'plan')->sole()->id.'/decision', ['approved' => true]);

        $this->assertSame('frontend', WorkRequest::find($id)->runs()->where('step', 'implement')->first()->agent->key);
    }

    public function test_manual_engine_mode_uses_one_engine_for_every_step(): void
    {
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename a method', 'engine_mode' => 'claude'])->json('data.id');

        $this->assertSame('claude', WorkRequest::find($id)->runs()->first()->engine);
    }

    public function test_engine_failure_fails_the_request(): void
    {
        FakeCli::fake(fn () => json_encode(['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true, 'result' => 'Not logged in'])."\n");

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename a method'])->json('data.id');

        $request = WorkRequest::find($id);
        $this->assertSame(RequestStatus::Failed, $request->status);
        $this->assertStringContainsString('Not logged in', $request->summary);
    }

    public function test_only_one_active_request_per_project(): void
    {
        $this->fakeAgents();

        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'First change please'])->assertCreated();
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Second change please'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_an_approval_cannot_be_decided_twice(): void
    {
        $this->fakeAgents();

        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename a method']);
        $plan = Approval::where('kind', 'plan')->sole();

        $this->postJson("/api/approvals/{$plan->id}/decision", ['approved' => true])->assertOk();
        $this->postJson("/api/approvals/{$plan->id}/decision", ['approved' => true])->assertStatus(409);
    }

    public function test_dashboard_payload(): void
    {
        $this->fakeAgents();
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename a method']);

        $this->getJson("/api/projects/{$this->project->id}/dashboard")
            ->assertOk()
            ->assertJsonCount(10, 'data.agents')
            ->assertJsonPath('data.current_request.status', 'needs_approval')
            ->assertJsonCount(1, 'data.approvals')
            ->assertJsonPath('data.activity.0.agent_key', 'architect')
            ->assertJsonPath('data.stream.0.type', 'status');
    }
}
