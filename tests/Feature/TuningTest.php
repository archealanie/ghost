<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\WorkRequest;
use App\Workflows\WorkflowDefinition;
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

    public function test_a_run_option_can_give_every_story_to_one_developer(): void
    {
        $this->fakeAgents(['brief' => ["# Brief\n## Story 1: Add export button\nGiven... Security: no\n## Story 2: Export API\nGiven... Security: no\nCOMPLEXITY: low"]]);
        $this->project->update(['run_defaults' => ['gates' => ['plan' => false, 'architecture' => false]]]);
        $option = ['label' => 'Build', 'steps' => ['brief', 'implement']];
        $saved = collect($this->postJson('/api/phase-presets', $option)->assertCreated()->json('data'))->firstWhere('saved', true);
        $this->assertNull($saved['developers'], 'both developers, as before');

        $builders = function () use ($saved) {
            WorkRequest::query()->update(['status' => RequestStatus::Completed]);
            $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Add an export button and API', 'type' => 'feature', 'phase_preset' => $saved['key'], 'suggest_git' => false])->assertCreated()->json('data.id');

            return WorkRequest::find($id)->runs()->where('step', 'implement')->with('agent')->orderBy('id')->get()->pluck('agent.key')->unique()->values()->all();
        };
        $url = "/api/phase-presets/{$saved['id']}";

        $this->assertContains('frontend', $builders());

        $this->patchJson($url, ['steps' => $option['steps'], 'developers' => ['backend']])->assertOk()->assertJsonFragment(['developers' => ['backend']]);
        $this->assertSame(['backend'], $builders());

        // A rename keeps who builds.
        $this->patchJson($url, ['label' => 'Build it'])->assertOk()->assertJsonFragment(['developers' => ['backend']]);

        $this->patchJson($url, ['steps' => $option['steps'], 'developers' => ['frontend']])->assertOk();
        $this->assertSame(['frontend'], $builders());

        $this->patchJson($url, ['steps' => $option['steps'], 'developers' => ['qa']])->assertJsonValidationErrors('developers.0');
        $this->patchJson($url, ['steps' => $option['steps'], 'developers' => []])->assertJsonValidationErrors('developers');
    }

    public function test_the_flow_of_a_request_type_can_be_shown_without_a_project(): void
    {
        $steps = $this->postJson('/api/preview', ['type' => 'feature', 'developers' => ['frontend']])->assertOk()->json('data.steps');
        $this->assertSame(WorkflowDefinition::load('feature')->stepIds(), array_column($steps, 'id'));
        $this->assertNotNull(collect($steps)->firstWhere('id', 'implement')['engine']);
    }
}
