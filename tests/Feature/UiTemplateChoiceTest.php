<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\DocTemplate;
use App\Models\WorkRequest;
use App\Services\AgentDefaults;
use Tests\Support\WorkflowTestCase;

/** Saved UI templates are optional: Ghost asks which one a new project uses, or lets the agents design it. */
class UiTemplateChoiceTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DocTemplate::create(['kind' => 'design', 'code' => 'MOSAIC', 'name' => 'Mosaic UI', 'use_for' => ['frontend', 'review'], 'body' => "## Colours\nViolet accent, gray surfaces, dark mode."]);
        DocTemplate::create(['kind' => 'design', 'code' => 'PLAIN', 'name' => 'Plain UI', 'use_for' => ['frontend'], 'body' => "## Colours\nBlack and white only, no shadows."]);
        $this->project->update(['kind' => 'greenfield', 'suggest_git' => false]);
    }

    private function newProject(string $body = 'A to-do app with a list screen'): int
    {
        return $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => $body, 'type' => 'new_project', 'phases' => ['architecture', 'implement'], 'gates' => ['architecture' => false, 'environment' => false]])
            ->assertCreated()->json('data.id');
    }

    private function prompt(int $id, string $step): string
    {
        return (string) WorkRequest::find($id)->runs()->where('step', $step)->value('prompt');
    }

    public function test_a_new_project_asks_which_ui_design_to_use_before_any_agent_runs(): void
    {
        $this->fakeAgents();
        $id = $this->newProject();

        $question = Approval::where('work_request_id', $id)->where('kind', 'design')->sole();
        $this->assertSame(['MOSAIC', 'PLAIN'], array_column($question->payload['options'], 'code'));
        $this->assertSame([], $this->steps($id));

        $this->postJson("/api/approvals/{$question->id}/decision", ['approved' => true, 'ui_template' => 'mosaic'])->assertOk();

        $this->assertSame('MOSAIC', $this->project->fresh()->ui_template);
        $this->assertStringContainsString('## UI design template: MOSAIC', $this->prompt($id, 'architecture'));
        $this->assertStringContainsString('Plan or set up its foundation', $this->prompt($id, 'architecture'));
        $this->assertStringNotContainsString('PLAIN', $this->prompt($id, 'architecture'));
    }

    public function test_let_ghost_decide_means_no_saved_template_and_the_agents_design_it(): void
    {
        $this->fakeAgents();
        $id = $this->newProject('A to-do app: build the list page UI');

        $this->postJson('/api/approvals/'.Approval::where('kind', 'design')->sole()->id.'/decision', ['approved' => true, 'ui_template' => 'auto'])->assertOk();

        $this->assertSame('auto', $this->project->fresh()->ui_template);
        $implement = $this->prompt($id, 'implement');
        $this->assertStringContainsString('The user chose no saved UI template for this project: design it yourself.', $implement);
        $this->assertStringNotContainsString('## UI design template', $implement);
    }

    public function test_an_unknown_choice_is_refused_and_nothing_starts(): void
    {
        $this->fakeAgents();
        $id = $this->newProject();
        $question = Approval::where('kind', 'design')->sole();

        $this->postJson("/api/approvals/{$question->id}/decision", ['approved' => true, 'ui_template' => 'NOPE'])->assertJsonValidationErrors(['ui_template']);
        $this->assertSame('pending', $question->fresh()->status->value);
        $this->assertSame([], $this->steps($id));
    }

    public function test_no_question_without_templates_when_the_request_names_one_or_outside_new_projects(): void
    {
        $this->fakeAgents();

        // The request names it: chosen without asking.
        $this->newProject('A to-do app styled with PLAIN');
        $this->assertSame(0, Approval::where('kind', 'design')->count());
        $this->assertSame('PLAIN', $this->project->fresh()->ui_template);

        // A feature in a project that never chose: no question, and no saved design applies.
        $this->project->update(['ui_template' => null]);
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Restyle the list page', 'type' => 'adjustment', 'phases' => ['implement']])->json('data.id');
        $this->assertSame(0, Approval::where('kind', 'design')->count());
        $this->assertStringNotContainsString('UI design', $this->prompt($id, 'implement'));

        // No UI templates saved: a new project starts straight away.
        DocTemplate::query()->delete();
        $this->project->update(['ui_template' => null]);
        $id = $this->newProject();
        $this->assertSame(0, Approval::where('kind', 'design')->count());
        $this->assertNotSame([], $this->steps($id));
    }

    public function test_you_can_change_a_projects_ui_design_later(): void
    {
        $this->patchJson("/api/projects/{$this->project->id}", ['ui_template' => 'plain'])->assertOk()->assertJsonPath('data.ui_template', 'PLAIN');
        $this->patchJson("/api/projects/{$this->project->id}", ['ui_template' => 'auto'])->assertOk()->assertJsonPath('data.ui_template', 'auto');
        $this->patchJson("/api/projects/{$this->project->id}", ['ui_template' => null])->assertOk()->assertJsonPath('data.ui_template', null);
        $this->patchJson("/api/projects/{$this->project->id}", ['ui_template' => 'NOPE'])->assertJsonValidationErrors(['ui_template']);
    }

    public function test_agent_instructions_say_ui_templates_are_optional(): void
    {
        foreach (['frontend', 'reviewer', 'architect', 'devops'] as $key) {
            $this->assertStringContainsString('"UI design template" section', AgentDefaults::for($key)['instructions'], $key);
            $this->assertStringContainsString('"UI design template" section', Agent::byKey($key)->instructions, $key);
        }
    }
}
