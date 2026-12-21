<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** Skills are shared by every project, assigned to agents, and reach only those agents' prompts. */
class SkillsTest extends WorkflowTestCase
{
    public function test_a_skill_is_created_edited_assigned_and_deleted_as_a_file(): void
    {
        $created = $this->postJson('/api/skills', [
            'name' => 'Laravel conventions', 'description' => 'How this team writes Laravel', 'body' => "# Rules\n- Thin controllers", 'agents' => ['backend'],
        ])->assertCreated()->json('data');

        $this->assertSame('laravel-conventions', $created['slug']);
        $file = $this->dir.'-skills/laravel-conventions/SKILL.md';
        $this->assertFileExists($file);
        $this->assertStringContainsString('- Thin controllers', File::get($file));

        // The Agents page gives it to one more agent; Tuning edits the text.
        $this->postJson('/api/skills/laravel-conventions/assign', ['agent' => 'reviewer', 'assigned' => true])
            ->assertOk()->assertJsonPath('data.agents', ['backend', 'reviewer']);
        $this->putJson('/api/skills/laravel-conventions', ['description' => 'Team Laravel rules'])
            ->assertOk()->assertJsonPath('data.description', 'Team Laravel rules')->assertJsonPath('data.agents', ['backend', 'reviewer']);
        $this->postJson('/api/skills/laravel-conventions/assign', ['agent' => 'backend', 'assigned' => false])
            ->assertJsonPath('data.agents', ['reviewer']);

        $this->getJson('/api/skills')->assertJsonCount(1, 'data');
        $this->deleteJson('/api/skills/laravel-conventions')->assertNoContent();
        $this->assertDirectoryDoesNotExist($this->dir.'-skills/laravel-conventions');
    }

    public function test_bad_names_unknown_agents_and_path_tricks_are_refused(): void
    {
        $this->postJson('/api/skills', ['name' => 'X', 'agents' => ['nobody']])->assertUnprocessable();
        $this->putJson('/api/skills/..%2Fsecrets', ['name' => 'Hack'])->assertNotFound();
        $this->deleteJson('/api/skills/missing')->assertNotFound();
    }

    public function test_the_agent_gets_its_skills_by_name_and_file_never_their_text(): void
    {
        $this->postJson('/api/skills', ['name' => 'Review checklist', 'body' => 'SECRET CHECKLIST TEXT', 'agents' => ['reviewer']]);
        $this->postJson('/api/skills', ['name' => 'Old habit', 'agents' => ['reviewer'], 'enabled' => false]);
        $this->fakeAgents();

        $runs = $this->runBugfix('Fix rounding');

        $this->assertStringContainsString('## Your skills', $runs['review']->prompt);
        $file = ".aiw/runs/{$runs['review']->work_request_id}/skills/review-checklist.md";
        $this->assertStringContainsString("- Review checklist: `$file`", $runs['review']->prompt);
        $this->assertSame("SECRET CHECKLIST TEXT\n", File::get($this->dir.'/'.$file), 'agents can read only the project folder');
        $this->assertStringNotContainsString('SECRET CHECKLIST TEXT', $runs['review']->prompt, 'the agent reads it only if the step needs it');
        $this->assertStringNotContainsString('Old habit', $runs['review']->prompt, 'a skill turned off is left out');
        $this->assertStringNotContainsString('## Your skills', $runs['implement']->prompt, 'not assigned to the developer');
    }

    public function test_saving_from_the_form_clears_old_keyword_and_type_filters(): void
    {
        $this->postJson('/api/skills', ['name' => 'Migrations', 'agents' => ['backend'], 'keywords' => ['migration'], 'types' => ['feature']]);
        $this->putJson('/api/skills/migrations', ['keywords' => [], 'types' => []])
            ->assertJsonPath('data.keywords', [])->assertJsonPath('data.types', []);
        $this->fakeAgents();

        $this->assertStringContainsString('- Migrations:', $this->runBugfix('Fix rounding')['implement']->prompt);
    }

    public function test_every_project_uses_the_same_skills(): void
    {
        $this->postJson('/api/skills', ['name' => 'Vue a11y', 'body' => 'Label every input.', 'agents' => ['reviewer']])->assertCreated();
        $this->fakeAgents();
        $this->assertStringContainsString('- Vue a11y:', $this->runBugfix('Fix rounding')['review']->prompt);

        $otherDir = $this->dir.'-other';
        File::ensureDirectoryExists($otherDir.'/.aiw');
        $this->project = Project::create(['name' => 'other', 'path' => $otherDir, 'kind' => 'brownfield']);
        $this->assertStringContainsString('- Vue a11y:', $this->runBugfix('Fix rounding')['review']->prompt);
        File::deleteDirectory($otherDir);
    }

    public function test_claude_runs_may_load_their_own_skills(): void
    {
        $this->fakeAgents();
        $this->runBugfix('Fix rounding');

        $claude = collect($this->calls)->firstWhere('bin', 'claude')['cmd'];
        $this->assertContains('Skill', explode(',', $claude[array_search('--allowedTools', $claude, true) + 1]));
    }

    /** @return Collection<string, AgentRun> runs by step */
    private function runBugfix(string $body)
    {
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => $body, 'type' => 'bugfix', 'phases' => ['implement', 'review'], 'suggest_git' => false])->json('data.id');

        return WorkRequest::find($id)->runs()->get()->keyBy('step');
    }
}
