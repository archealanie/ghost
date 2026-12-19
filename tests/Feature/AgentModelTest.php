<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentRun;
use Tests\Support\WorkflowTestCase;

/** A model id pinned on an agent is what its engine runs, on that engine only. */
class AgentModelTest extends WorkflowTestCase
{
    public function test_a_pinned_model_id_replaces_the_tier_model(): void
    {
        Agent::query()->update(['default_engine' => 'claude', 'model' => 'claude-opus-5-5']);
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');

        // The CLI's own report later overwrites run.model, so check what Ghost asked for.
        $this->assertTrue(AgentRun::where('work_request_id', $id)->where('engine', 'claude')->exists());
        $claude = collect($this->calls)->firstWhere('bin', 'claude');
        $this->assertContains('claude-opus-5-5', $claude['cmd']);
    }

    public function test_a_fallback_engine_ignores_a_model_id_meant_for_another_vendor(): void
    {
        Agent::query()->update(['default_engine' => 'claude', 'model' => 'claude-opus-5-5']);
        config(['ghost.engines.claude.enabled' => false]);
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement']])->json('data.id');

        $this->assertFalse(AgentRun::where('work_request_id', $id)->where('engine', 'claude')->exists());
        foreach ($this->calls as $call) {
            $this->assertNotContains('claude-opus-5-5', $call['cmd']);
        }
    }
}
