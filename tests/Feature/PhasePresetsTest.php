<?php

namespace Tests\Feature;

use App\Models\PhasePreset;
use App\Models\Project;
use App\Workflows\WorkflowDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhasePresetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_saved_option_is_listed_after_the_built_in_ones_and_can_be_renamed_and_deleted(): void
    {
        $list = $this->postJson('/api/phase-presets', ['label' => 'Spec + implement', 'steps' => ['spec', 'implement']])
            ->assertCreated()
            ->json('data');
        $saved = collect($list)->firstWhere('saved', true);
        $this->assertSame('Spec + implement', $saved['label']);
        $this->assertSame(['spec', 'implement'], $saved['steps']);
        $this->assertSame('saved_'.$saved['id'], $saved['key']);
        $this->assertSame('full', $list[0]['key'], 'built-in options come first');

        $this->postJson('/api/phase-presets', ['label' => 'spec + IMPLEMENT', 'steps' => ['spec']])->assertJsonValidationErrors('label');
        $this->postJson('/api/phase-presets', ['label' => 'Plan only', 'steps' => ['spec']])->assertJsonValidationErrors('label');
        $this->postJson('/api/phase-presets', ['label' => 'Empty', 'steps' => []])->assertJsonValidationErrors('steps');
        $this->postJson('/api/phase-presets', ['label' => 'Bad', 'steps' => ['rm -rf']])->assertJsonValidationErrors('steps.0');

        $this->patchJson("/api/phase-presets/{$saved['id']}", ['label' => 'Spec then build'])
            ->assertOk()
            ->assertJsonPath('data.'.(count($list) - 1).'.label', 'Spec then build');

        $this->deleteJson("/api/phase-presets/{$saved['id']}")->assertOk();
        $this->assertSame(0, PhasePreset::count());
    }

    public function test_a_request_can_use_a_saved_option_and_each_workflow_keeps_only_its_own_steps(): void
    {
        $project = Project::create(['path' => '/tmp/alpha', 'name' => 'alpha', 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => []]);
        $this->postJson('/api/phase-presets', ['label' => 'Spec + implement', 'steps' => ['spec', 'implement', 'not_a_step']])->assertCreated();
        $key = PhasePreset::first()->key;

        $definition = WorkflowDefinition::load('adjustment');
        $option = collect($definition->presets())->firstWhere('key', $key);
        $this->assertNotNull($option);
        $this->assertTrue($option['saved']);
        $this->assertSame(array_values(array_intersect($definition->stepIds(), ['spec', 'implement'])), $option['steps']);

        // The dashboard (composer dropdown) lists it too.
        $this->getJson("/api/projects/{$project->id}/dashboard")->assertOk()->assertJsonFragment(['key' => $key, 'saved' => true]);
    }

    public function test_you_can_change_the_steps_of_a_saved_option(): void
    {
        $this->postJson('/api/phase-presets', ['label' => 'Spec + implement', 'steps' => ['spec', 'brief', 'implement']])->assertCreated();
        $preset = PhasePreset::first();

        $list = $this->patchJson("/api/phase-presets/{$preset->id}", ['steps' => ['brief', 'implement', 'test']])->assertOk()->json('data');
        $saved = collect($list)->firstWhere('id', $preset->id);
        $this->assertSame(['brief', 'implement', 'test'], $saved['steps']);
        $this->assertSame('Spec + implement', $saved['label'], 'changing steps keeps the name');

        // Name and steps together; the key stays, so projects that remember it keep it.
        $this->patchJson("/api/phase-presets/{$preset->id}", ['label' => 'Build and test', 'steps' => ['implement', 'test']])->assertOk();
        $this->assertSame(['label' => 'Build and test', 'steps' => ['implement', 'test'], 'key' => $preset->key], PhasePreset::first()->only(['label', 'steps', 'key']));

        $this->patchJson("/api/phase-presets/{$preset->id}", ['steps' => []])->assertJsonValidationErrors('steps');
        $this->patchJson("/api/phase-presets/{$preset->id}", ['steps' => ['Bad step']])->assertJsonValidationErrors('steps.0');
        $this->patchJson("/api/phase-presets/{$preset->id}", [])->assertJsonValidationErrors(['label', 'steps']);
    }

    public function test_deleting_an_option_resets_projects_that_remembered_it(): void
    {
        $this->postJson('/api/phase-presets', ['label' => 'Quick', 'steps' => ['implement']])->assertCreated();
        $preset = PhasePreset::first();
        $project = Project::create(['path' => '/tmp/beta', 'name' => 'beta', 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => [],
            'default_phases' => ['preset' => $preset->key, 'steps' => null]]);
        $other = Project::create(['path' => '/tmp/gamma', 'name' => 'gamma', 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => [],
            'default_phases' => ['preset' => 'plan', 'steps' => null]]);

        $this->deleteJson("/api/phase-presets/{$preset->id}")->assertOk();

        $this->assertNull($project->fresh()->default_phases);
        $this->assertSame('plan', $other->fresh()->default_phases['preset']);
    }
}
