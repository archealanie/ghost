<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Services\ReviewFindings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReviewFindingsTest extends TestCase
{
    use RefreshDatabase;

    private Agent $reviewer;

    private Agent $developer;

    protected function setUp(): void
    {
        parent::setUp();
        $agent = fn (string $key, string $name) => Agent::create(['key' => $key, 'name' => $name, 'role' => $name, 'phase' => 'build', 'instructions' => '-']);
        $this->reviewer = $agent('reviewer', 'Reviewer');
        $this->developer = $agent('dev', 'Developer');
    }

    public function test_a_rounds_verdict_and_first_findings_are_summarized_from_its_output(): void
    {
        $findings = app(ReviewFindings::class);
        $output = "Intro.\n- not a finding\n\n## Findings\n- **Missing** null check in `Foo::bar`\n* See [docs](http://x)\n- third\n- fourth\n\n## Notes\n- ignored\n\nVERDICT: PASS\nVERDICT: CHANGES";

        $this->assertSame('changes', $findings->verdict($output), 'the last verdict line wins');
        $this->assertSame('tests_fail', $findings->verdict('TESTS: FAIL'));
        $this->assertSame('changes', $findings->verdict('SECURITY: FAIL'));
        $this->assertNull($findings->verdict('All good.'));
        $this->assertSame(['Missing null check in Foo::bar', 'See docs', 'third'], $findings->findings($output));
        $this->assertSame(['first', 'second'], $findings->findings("- first\nText\n- second"));
    }

    public function test_emoji_with_a_0x85_byte_never_splits_a_finding_into_invalid_utf8(): void
    {
        // 🌅 is F0 9F 8C 85: a regex \R without /u treats its last byte as a line break.
        $request = $this->request($this->project('alpha'), 'Themes');
        $review = $this->agentRun($request, 'review', RunStatus::Succeeded, "VERDICT: PASS\n\n- Emblem shows 🌲 for Forest and 🌅 for Sunset\n- second");

        $summary = app(ReviewFindings::class)->summarize($review);
        $this->assertSame(['Emblem shows 🌲 for Forest and 🌅 for Sunset', 'second'], $summary['findings']);
        $review->fill($summary)->save();
        $this->assertSame($summary['findings'], $review->fresh()->findings);
    }

    public function test_a_finished_review_run_stores_its_summary_but_other_steps_do_not(): void
    {
        $request = $this->request($this->project('alpha'), 'Rename label');
        $review = $this->agentRun($request, 'review', RunStatus::Succeeded, "## Findings\n- Rename the test too\nVERDICT: CHANGES");
        $implement = $this->agentRun($request, 'implement', RunStatus::Succeeded, "- changed things\nVERDICT: PASS");

        $this->assertSame(['verdict' => 'changes', 'findings' => ['Rename the test too']], app(ReviewFindings::class)->summarize($review));
        $this->assertSame(['verdict' => null, 'findings' => null], app(ReviewFindings::class)->summarize($implement));
    }

    public function test_the_list_is_paginated_filtered_and_never_carries_outputs(): void
    {
        $alpha = $this->project('alpha');
        $beta = $this->project('beta');
        $first = $this->request($alpha, 'Rename label');
        $this->agentRun($first, 'implement', RunStatus::Succeeded, 'done');
        $sentBack = $this->agentRun($first, 'review', RunStatus::Succeeded, str_repeat('x', 50000)."\n- Rename the test too\nVERDICT: CHANGES");
        $this->agentRun($first, 'implement', RunStatus::Succeeded, 'reworked');
        $this->agentRun($first, 'review', RunStatus::Succeeded, 'VERDICT: PASS');
        $this->agentRun($this->request($beta, 'Export'), 'test', RunStatus::Failed, "Not logged in\nmore");

        $all = $this->getJson('/api/review-findings')->assertOk()->assertJsonCount(3, 'data');
        $this->assertStringNotContainsString('xxxxx', $all->getContent());
        $all->assertJsonPath('data.0.verdict', 'failed')
            ->assertJsonPath('data.0.findings', ['Not logged in'])
            ->assertJsonPath('data.0.project_name', 'beta')
            ->assertJsonPath('data.1.verdict', 'pass')
            ->assertJsonPath('data.1.round', 2)
            ->assertJsonPath('data.2.id', $sentBack->id)
            ->assertJsonPath('data.2.round', 1)
            ->assertJsonPath('data.2.verdict', 'changes')
            ->assertJsonPath('data.2.findings', ['Rename the test too'])
            ->assertJsonPath('data.2.reworked_by', 'Developer')
            ->assertJsonPath('data.2.request_title', 'Rename label')
            ->assertJsonMissingPath('data.0.output')
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/review-findings?filter=sent_back')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sentBack->id);
        $this->getJson('/api/review-findings?filter=passed')->assertJsonCount(1, 'data');
        $this->getJson('/api/review-findings?filter=failed')->assertJsonCount(1, 'data');
        $this->getJson("/api/review-findings?project_id={$alpha->id}")->assertJsonCount(2, 'data');
        $this->getJson('/api/review-findings?filter=bogus')->assertUnprocessable();
    }

    public function test_the_run_endpoint_returns_the_rounds_verdict_for_the_card(): void
    {
        $run = $this->agentRun($this->request($this->project('alpha'), 'Rename'), 'test', RunStatus::Succeeded, 'TESTS: PASS');

        $this->getJson("/api/runs/{$run->id}")->assertOk()->assertJsonPath('data.run.verdict', 'tests_pass');
    }

    private function project(string $name): Project
    {
        return Project::create(['path' => "/tmp/{$name}", 'name' => $name, 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => []]);
    }

    private function request(Project $project, string $title): WorkRequest
    {
        return $project->workRequests()->create([
            'type' => RequestType::Adjustment, 'workflow' => 'adjustment', 'title' => $title, 'body' => $title,
            'engine_mode' => 'auto', 'status' => RequestStatus::Completed,
        ]);
    }

    /** A finished run, summarized the way AgentRunner does when a run ends. */
    private function agentRun(WorkRequest $request, string $step, RunStatus $status, string $output): AgentRun
    {
        $run = $request->runs()->create([
            'agent_id' => $step === 'implement' ? $this->developer->id : $this->reviewer->id,
            'step' => $step, 'engine' => 'claude', 'status' => $status, 'prompt' => '-', 'output' => $output,
            'started_at' => now(), 'finished_at' => now(),
        ]);
        $run->fill(app(ReviewFindings::class)->summarize($run))->save();

        return $run;
    }
}
