<?php

namespace Tests\Feature;

use App\Models\WorkRequest;
use Tests\Support\WorkflowTestCase;

/** The project's tuning (approval stops, token budget) applies to every new request, chat ones included. */
class TuningTest extends WorkflowTestCase
{
    public function test_project_tuning_is_saved_and_used_by_new_requests(): void
    {
        $this->fakeAgents();
        $this->patchJson("/api/projects/{$this->project->id}", ['run_defaults' => ['gates' => ['handoff' => false, 'review' => true], 'budget_tokens' => 1200000]])
            ->assertOk()
            ->assertJsonPath('data.run_defaults.budget_tokens', 1200000);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->json('data.id');
        $request = WorkRequest::find($id);

        $this->assertSame(1200000, $request->budget_tokens);
        $this->assertFalse($request->gates['handoff']);
        $this->assertTrue($request->gates['review']);
        $this->assertTrue($request->gates['plan'], 'stops the project leaves out keep Ghost\'s default');
    }

    public function test_a_request_can_still_override_the_tuning(): void
    {
        $this->fakeAgents();
        $this->project->update(['run_defaults' => ['gates' => ['handoff' => false], 'budget_tokens' => 1200000]]);

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false, 'gates' => ['handoff' => true], 'budget_tokens' => 300000])->json('data.id');
        $request = WorkRequest::find($id);

        $this->assertSame(300000, $request->budget_tokens);
        $this->assertTrue($request->gates['handoff']);
    }

    public function test_unknown_stops_and_tiny_budgets_are_refused(): void
    {
        $this->patchJson("/api/projects/{$this->project->id}", ['run_defaults' => ['gates' => ['deploy' => true]]])->assertUnprocessable();
        $this->patchJson("/api/projects/{$this->project->id}", ['run_defaults' => ['budget_tokens' => 5]])->assertUnprocessable();
    }
}
