<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** Project skills live in .aiw/skills/, are assigned to agents, and reach only those agents' prompts. */
class SkillsTest extends WorkflowTestCase
{
    public function test_a_skill_is_created_edited_assigned_and_deleted_as_a_file_in_aiw(): void
    {
        $created = $this->postJson("/api/projects/{$this->project->id}/skills", [
            'name' => 'Laravel conventions', 'description' => 'How this team writes Laravel', 'body' => "# Rules\n- Thin controllers", 'agents' => ['backend'],
        ])->assertCreated()->json('data');

        $this->assertSame('laravel-conventions', $created['slug']);
        $file = $this->dir.'/.aiw/skills/laravel-conventions/SKILL.md';
        $this->assertFileExists($file);
        $this->assertStringContainsString('- Thin controllers', File::get($file));

        // The Agents page gives it to one more agent; Tuning edits the text.
        $this->postJson("/api/projects/{$this->project->id}/skills/laravel-conventions/assign", ['agent' => 'reviewer', 'assigned' => true])
            ->assertOk()->assertJsonPath('data.agents', ['backend', 'reviewer']);
        $this->putJson("/api/projects/{$this->project->id}/skills/laravel-conventions", ['description' => 'Team Laravel rules'])
            ->assertOk()->assertJsonPath('data.description', 'Team Laravel rules')->assertJsonPath('data.agents', ['backend', 'reviewer']);
        $this->postJson("/api/projects/{$this->project->id}/skills/laravel-conventions/assign", ['agent' => 'backend', 'assigned' => false])
            ->assertJsonPath('data.agents', ['reviewer']);

        $this->getJson("/api/projects/{$this->project->id}/skills")->assertJsonCount(1, 'data');
        $this->deleteJson("/api/projects/{$this->project->id}/skills/laravel-conventions")->assertNoContent();
        $this->assertDirectoryDoesNotExist($this->dir.'/.aiw/skills/laravel-conventions');
    }

    public function test_bad_names_unknown_agents_and_path_tricks_are_refused(): void
    {
        $this->postJson("/api/projects/{$this->project->id}/skills", ['name' => 'X', 'agents' => ['nobody']])->assertUnprocessable();
        $this->putJson("/api/projects/{$this->project->id}/skills/..%2Fsecrets", ['name' => 'Hack'])->assertNotFound();
        $this->deleteJson("/api/projects/{$this->project->id}/skills/missing")->assertNotFound();
    }

    public function test_the_agent_gets_its_skills_by_name_and_file_never_their_text(): void
    {
        $this->postJson("/api/projects/{$this->project->id}/skills", ['name' => 'Review checklist', 'body' => 'SECRET CHECKLIST TEXT', 'agents' => ['reviewer']]);
        $this->postJson("/api/projects/{$this->project->id}/skills", ['name' => 'Old habit', 'agents' => ['reviewer'], 'enabled' => false]);
        $this->fakeAgents();

        $runs = $this->runBugfix('Fix rounding');

        $this->assertStringContainsString('## Your skills', $runs['review']->prompt);
        $this->assertStringContainsString('- Review checklist: `.aiw/skills/review-checklist/SKILL.md`', $runs['review']->prompt);
        $this->assertStringNotContainsString('SECRET CHECKLIST TEXT', $runs['review']->prompt, 'the agent reads it only if the step needs it');
        $this->assertStringNotContainsString('Old habit', $runs['review']->prompt, 'a skill turned off is left out');
        $this->assertStringNotContainsString('## Your skills', $runs['implement']->prompt, 'not assigned to the developer');
    }

    public function test_saving_from_the_form_clears_old_keyword_and_type_filters(): void
    {
        $this->postJson("/api/projects/{$this->project->id}/skills", ['name' => 'Migrations', 'agents' => ['backend'], 'keywords' => ['migration'], 'types' => ['feature']]);
        $this->putJson("/api/projects/{$this->project->id}/skills/migrations", ['keywords' => [], 'types' => []])
            ->assertJsonPath('data.keywords', [])->assertJsonPath('data.types', []);
        $this->fakeAgents();

        $this->assertStringContainsString('- Migrations:', $this->runBugfix('Fix rounding')['implement']->prompt);
    }

    public function test_skills_are_shared_through_the_library_and_copied_into_another_project(): void
    {
        config(['ghost.skill_library' => $this->dir.'-library']);
        $this->postJson("/api/projects/{$this->project->id}/skills", ['name' => 'Vue a11y', 'body' => 'Label every input.', 'agents' => ['frontend'], 'keywords' => ['form']]);
        $this->postJson("/api/projects/{$this->project->id}/skills/vue-a11y/share")->assertOk();
        $this->getJson('/api/skill-library')->assertJsonPath('data.0.slug', 'vue-a11y');

        $otherDir = $this->dir.'-other';
        File::ensureDirectoryExists($otherDir.'/.aiw');
        $other = Project::create(['name' => 'other', 'path' => $otherDir, 'kind' => 'brownfield']);
        $this->postJson("/api/projects/{$other->id}/skills-library/vue-a11y")->assertCreated()
            ->assertJsonPath('data.keywords', ['form'])->assertJsonPath('data.agents', ['frontend']);
        $this->assertStringContainsString('Label every input.', File::get($otherDir.'/.aiw/skills/vue-a11y/SKILL.md'));

        $this->deleteJson('/api/skill-library/vue-a11y')->assertNoContent();
        $this->getJson('/api/skill-library')->assertJsonCount(0, 'data');
        File::deleteDirectory($otherDir);
        File::deleteDirectory($this->dir.'-library');
    }

    public function test_a_skill_is_exported_as_a_native_cli_skill_and_listed(): void
    {
        File::ensureDirectoryExists($this->dir.'/.claude/skills/pdf');
        File::put($this->dir.'/.claude/skills/pdf/SKILL.md', "---\nname: pdf\ndescription: Work with PDFs\n---\nUse pdftotext.");
        $this->postJson("/api/projects/{$this->project->id}/skills", ['name' => 'Laravel conventions', 'description' => 'Any PHP change', 'body' => 'Thin controllers.']);

        $found = $this->postJson("/api/projects/{$this->project->id}/skills/laravel-conventions/export")->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(
            ['claude:pdf', 'claude:laravel-conventions', 'codex:laravel-conventions'],
            array_map(fn ($s) => $s['cli'].':'.$s['slug'], $found),
        );
        $native = File::get($this->dir.'/.claude/skills/laravel-conventions/SKILL.md');
        $this->assertStringContainsString("name: laravel-conventions\ndescription: \"Any PHP change\"", $native);
        $this->assertFileExists($this->dir.'/.agents/skills/laravel-conventions/SKILL.md');
        $this->getJson("/api/projects/{$this->project->id}/cli-skills")->assertJsonCount(3, 'data');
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
