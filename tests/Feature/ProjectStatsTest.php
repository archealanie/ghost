<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** The per-project dashboard counts only its own project's requests, runs, bugs and documents. */
class ProjectStatsTest extends WorkflowTestCase
{
    private function request(Project $project, string $type, RequestStatus $status, array $runs): WorkRequest
    {
        $agent = Agent::first() ?? Agent::create(['key' => 'reviewer', 'name' => 'Code Reviewer', 'role' => 'Reviews', 'sort' => 1]);
        $request = WorkRequest::create(['project_id' => $project->id, 'type' => $type, 'workflow' => $type, 'title' => "A {$type}", 'body' => 'x', 'status' => $status]);
        foreach ($runs as [$step, $runStatus, $verdict]) {
            AgentRun::create([
                'work_request_id' => $request->id, 'agent_id' => $agent->id, 'step' => $step, 'engine' => 'claude', 'prompt' => 'p',
                'status' => $runStatus, 'verdict' => $verdict, 'findings' => $verdict ? ['Missing validation on title'] : null,
                'tokens_in' => 100, 'tokens_out' => 20, 'started_at' => now()->subMinute(), 'finished_at' => now(),
            ]);
        }

        return $request;
    }

    public function test_counts_requests_runs_bugs_and_documents_for_one_project(): void
    {
        File::ensureDirectoryExists($this->project->memoryPath('adr'));
        File::put($this->project->memoryPath('architecture.md'), '# Architecture');
        File::put($this->project->memoryPath('adr/ADR-0001-x.md'), '# ADR');

        $this->request($this->project, 'feature', RequestStatus::Completed, [
            ['implement', RunStatus::Succeeded, null],
            ['review', RunStatus::Succeeded, 'changes'],
            ['implement', RunStatus::Succeeded, null],
            ['review', RunStatus::Succeeded, 'pass'],
            ['test', RunStatus::Succeeded, 'tests_fail'],
        ]);
        $this->request($this->project, 'bugfix', RequestStatus::Failed, [['implement', RunStatus::Failed, null]]);

        $other = Project::create(['name' => 'other', 'path' => sys_get_temp_dir(), 'kind' => 'brownfield']);
        $this->request($other, 'feature', RequestStatus::Completed, [['review', RunStatus::Succeeded, 'changes']]);

        $data = $this->getJson("/api/projects/{$this->project->id}/stats")->assertOk()->json('data');

        $this->assertSame(['total' => 2, 'completed' => 1, 'active' => 0, 'failed' => 1], $data['counters']['requests']);
        $this->assertSame(6, $data['counters']['runs']['total']);
        $this->assertSame(1, $data['counters']['runs']['failed']);
        // One review sent back + one failed test round + one bugfix request.
        $this->assertSame(3, $data['counters']['bugs']['total']);
        $this->assertSame(1, $data['counters']['bugs']['review']);
        $this->assertSame(1, $data['counters']['bugs']['tests']);
        $this->assertSame(720, $data['counters']['tokens']['in'] + $data['counters']['tokens']['out']);
        $this->assertCount(2, $data['findings']);
        $this->assertSame(['Missing validation on title'], $data['findings'][0]['findings']);

        $review = collect($data['checks'])->firstWhere('step', 'review');
        $this->assertSame([1, 1], [$review['passed'], $review['sent_back']]);

        $this->assertSame(1, $data['counters']['documents']['adr']);
        $this->assertContains('Decisions (ADR)', collect($data['documents'])->pluck('label')->all());
        $this->assertSame(6, collect($data['daily'])->sum('runs'));
    }

    public function test_range_must_be_a_known_number_of_days(): void
    {
        $this->getJson("/api/projects/{$this->project->id}/stats?days=30")->assertOk()->assertJsonPath('data.range.days', 30);
        $this->getJson("/api/projects/{$this->project->id}/stats?days=5")->assertUnprocessable();
    }

    public function test_range_leaves_out_older_runs(): void
    {
        $request = $this->request($this->project, 'feature', RequestStatus::Completed, [['implement', RunStatus::Succeeded, null]]);
        AgentRun::where('work_request_id', $request->id)->update(['created_at' => now()->subDays(40)]);
        WorkRequest::whereKey($request->id)->update(['created_at' => now()->subDays(40)]);

        $this->assertSame(0, $this->getJson("/api/projects/{$this->project->id}/stats?days=7")->json('data.counters.runs.total'));
        $this->assertSame(1, $this->getJson("/api/projects/{$this->project->id}/stats")->json('data.counters.runs.total'));
    }

    public function test_tickets_show_each_story_of_the_running_request(): void
    {
        $request = $this->request($this->project, 'new_project', RequestStatus::Running, [
            ['implement', RunStatus::Succeeded, null],
            ['review', RunStatus::Succeeded, 'changes'],
            ['implement', RunStatus::Succeeded, null],
            ['review', RunStatus::Succeeded, 'pass'],
        ]);
        AgentRun::where('work_request_id', $request->id)->update(['story' => 1]);
        AgentRun::create(['work_request_id' => $request->id, 'agent_id' => Agent::first()->id, 'step' => 'implement', 'story' => 2, 'engine' => 'claude', 'prompt' => 'p', 'status' => RunStatus::Running, 'started_at' => now()]);
        $request->forceFill(['current_step' => 'implement', 'state' => ['story' => 1, 'stories' => [
            ['n' => 1, 'title' => 'Import orders', 'file' => 'stories/01-import.md', 'security' => false],
            ['n' => 2, 'title' => 'Search API', 'file' => 'stories/02-search.md', 'security' => false],
            ['n' => 3, 'title' => 'KPI cards page', 'file' => 'stories/03-kpi.md', 'security' => true],
        ]]])->save();

        $tickets = $this->getJson("/api/projects/{$this->project->id}/stats")->assertOk()->json('data.tickets');

        $this->assertSame($request->id, $tickets['request']['id']);
        $this->assertSame(['done', 'in_progress', 'todo'], array_column($tickets['stories'], 'state'));
        $this->assertSame([2, 1, 0], array_column($tickets['stories'], 'rounds'));
        $this->assertSame(1, $tickets['stories'][0]['bugs']);
        $this->assertSame('pass', $tickets['stories'][0]['review']);
        $this->assertSame(['Missing validation on title'], $tickets['stories'][0]['findings'][0]['findings']);
        $this->assertSame(['total' => 3, 'done' => 1, 'in_progress' => 1, 'todo' => 1, 'bugs' => 1], $tickets['counts']);
        $this->assertSame("runs/{$request->id}/stories/01-import.md", $tickets['stories'][0]['file']);

        // Another request's tickets on demand.
        $this->getJson("/api/projects/{$this->project->id}/stats?request={$request->id}")->assertJsonPath('data.tickets.request.id', $request->id);
    }

    public function test_tickets_follow_the_current_request_even_when_it_has_none(): void
    {
        $old = $this->request($this->project, 'new_project', RequestStatus::Completed, [['implement', RunStatus::Succeeded, null]]);
        $old->forceFill(['state' => ['story' => 0, 'stories' => [['n' => 1, 'title' => 'Import orders', 'file' => null, 'security' => false]]]])->save();
        $now = $this->request($this->project, 'adjustment', RequestStatus::Running, [['implement', RunStatus::Running, null]]);
        $this->request($this->project, 'feature', RequestStatus::Waiting, []);
        $url = "/api/projects/{$this->project->id}/stats";

        // Running: its own (empty) list, not the old request's tickets, which stay one pick away.
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.tickets.request.id', $now->id)
            ->assertJsonPath('data.tickets.stories', [])
            ->assertJsonPath('data.tickets.choices.0.id', $now->id)
            ->assertJsonPath('data.tickets.choices.0.tickets', false)
            ->assertJsonPath('data.tickets.choices.1.id', $old->id)
            ->assertJsonPath('data.tickets.choices.1.tickets', true);
        $this->getJson("$url?request={$old->id}")->assertJsonPath('data.tickets.stories.0.title', 'Import orders');

        // Still the same after it finishes.
        $now->forceFill(['status' => RequestStatus::Completed])->save();
        $this->getJson($url)->assertJsonPath('data.tickets.request.id', $now->id);
    }

    public function test_a_story_ghost_paused_shows_as_paused_with_the_reason(): void
    {
        $request = $this->request($this->project, 'new_project', RequestStatus::Paused, [['implement', RunStatus::Succeeded, null], ['review', RunStatus::Succeeded, 'changes']]);
        AgentRun::where('work_request_id', $request->id)->update(['story' => 1]);
        $request->forceFill(['current_step' => 'diagnose', 'state' => ['story' => 0, 'hold' => ['why' => 'stuck', 'text' => 'Code Reviewer still reports problems.'], 'stories' => [
            ['n' => 1, 'title' => 'Import orders', 'file' => 'stories/01-import.md', 'security' => false],
            ['n' => 2, 'title' => 'Search API', 'file' => 'stories/02-search.md', 'security' => false],
        ]]])->save();

        $tickets = $this->getJson("/api/projects/{$this->project->id}/stats")->assertOk()->json('data.tickets');

        $this->assertSame(['paused', 'todo'], array_column($tickets['stories'], 'state'));
        $this->assertSame('Code Reviewer still reports problems.', $tickets['request']['hold']);
        $this->assertSame(1, $tickets['counts']['in_progress']);
    }
}
