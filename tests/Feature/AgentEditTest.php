<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Project;
use App\Services\AgentDefaults;
use App\Services\ProjectEnvironment;
use Database\Seeders\AgentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Agents page edits name, role and instructions, and can go back to Ghost's defaults. */
class AgentEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AgentSeeder::class);
    }

    public function test_you_can_edit_an_agent_and_restore_its_defaults(): void
    {
        $qa = Agent::byKey('qa');
        $this->getJson('/api/agents')->assertJsonPath('data.7.key', 'qa')->assertJsonPath('data.7.customized', false);

        $this->patchJson("/api/agents/{$qa->id}", ['name' => 'Tester', 'role' => 'Breaks things', 'instructions' => 'Run everything twice. End with TESTS: PASS or TESTS: FAIL.'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Tester')
            ->assertJsonPath('data.customized', true)
            ->assertJsonPath('data.default.name', 'QA Engineer');

        $this->postJson("/api/agents/{$qa->id}/defaults")
            ->assertOk()
            ->assertJsonPath('data.name', 'QA Engineer')
            ->assertJsonPath('data.instructions', AgentDefaults::for('qa')['instructions'])
            ->assertJsonPath('data.customized', false);
    }

    public function test_the_editor_pins_engine_and_an_exact_model(): void
    {
        $dev = Agent::byKey('backend');
        $this->patchJson("/api/agents/{$dev->id}", ['default_engine' => 'codex', 'tier' => 'deep', 'model' => 'gpt-5-codex'])
            ->assertOk()
            ->assertJsonPath('data.default_engine', 'codex')
            ->assertJsonPath('data.model', 'gpt-5-codex')
            ->assertJsonPath('data.pinned', true);

        // Back to Auto clears the model.
        $this->patchJson("/api/agents/{$dev->id}", ['default_engine' => 'claude', 'tier' => null, 'model' => null])
            ->assertOk()
            ->assertJsonPath('data.model', null)
            ->assertJsonPath('data.pinned', false);

        $this->patchJson("/api/agents/{$dev->id}", ['model' => 'rm -rf /'])->assertJsonValidationErrors(['model']);
    }

    public function test_edits_are_validated(): void
    {
        $qa = Agent::byKey('qa');
        $this->patchJson("/api/agents/{$qa->id}", ['name' => '', 'instructions' => 'short'])->assertJsonValidationErrors(['name', 'instructions']);
    }

    public function test_upgrade_moves_only_agents_you_never_edited(): void
    {
        Agent::byKey('reviewer')->update(['instructions' => AgentDefaults::previous()['reviewer'][0], 'role' => 'Reviews the diff']);
        Agent::byKey('qa')->update(['instructions' => 'My own QA rules.']);

        (require database_path('migrations/2026_12_17_000100_upgrade_agent_instructions.php'))->up();

        $this->assertSame(AgentDefaults::for('reviewer')['instructions'], Agent::byKey('reviewer')->instructions);
        $this->assertSame('Checks the request is really done', Agent::byKey('reviewer')->role);
        $this->assertSame('My own QA rules.', Agent::byKey('qa')->instructions);
    }

    public function test_new_instructions_tell_reviewer_and_qa_to_judge_the_real_code(): void
    {
        $this->assertStringContainsString('An empty or small diff is not a finding', Agent::byKey('reviewer')->instructions);
        $this->assertStringContainsString('stale build', Agent::byKey('reviewer')->instructions);
        $this->assertStringContainsString('Never report a check you did not run as passing', Agent::byKey('qa')->instructions);
        // Not being able to reach a running app (no Docker, no browser in the worker) is not a failure.
        $this->assertStringContainsString('is not a failure', Agent::byKey('qa')->instructions);
        $this->assertStringContainsString('FAIL only when a check you ran fails', Agent::byKey('qa')->instructions);
        $this->assertStringContainsString('reproduce it first', Agent::byKey('frontend')->instructions);
        $this->assertStringContainsString('designer of the UI you build', Agent::byKey('frontend')->instructions);
        $this->assertStringContainsString('WCAG AA', Agent::byKey('frontend')->instructions);
    }

    public function test_qa_on_yesterdays_text_moves_to_the_new_rule(): void
    {
        Agent::byKey('qa')->update(['instructions' => AgentDefaults::previous()['qa'][1]]);
        $this->assertStringNotContainsString('is not a failure', Agent::byKey('qa')->instructions);

        $this->assertContains('qa', AgentDefaults::upgradeUnedited());
        $this->assertStringContainsString('is not a failure', Agent::byKey('qa')->instructions);
    }

    public function test_frontend_dev_gets_the_design_brief_unless_you_edited_it(): void
    {
        $frontend = Agent::byKey('frontend');
        $frontend->update(['instructions' => AgentDefaults::previous()['frontend'][1], 'role' => 'Implements UI changes']);

        $this->assertSame(['frontend'], AgentDefaults::upgradeUnedited());
        $this->assertStringContainsString('designer of the UI you build', $frontend->fresh()->instructions);
        $this->assertSame('Designs and builds the UI', $frontend->fresh()->role);

        $frontend->update(['instructions' => 'My own frontend rules.']);
        $this->assertSame([], AgentDefaults::upgradeUnedited());
        $this->assertSame('My own frontend rules.', $frontend->fresh()->instructions);
    }

    public function test_project_environment_can_be_saved_outside_a_run(): void
    {
        $project = Project::create(['name' => 'todo', 'path' => sys_get_temp_dir(), 'kind' => 'brownfield']);
        config(['ghost.reserved_ports' => [8080]]);

        $this->putJson("/api/projects/{$project->id}/environment", ['connection' => ['driver' => 'mysql', 'host' => 'redis', 'port' => 6379, 'database' => 'x']])
            ->assertJsonValidationErrors('connection');
        $this->putJson("/api/projects/{$project->id}/environment", ['connection' => ['driver' => 'sqlite', 'app_port' => 8080]])
            ->assertJsonValidationErrors('connection');

        $this->putJson("/api/projects/{$project->id}/environment", ['connection' => ['driver' => 'sqlite', 'app_port' => 1]])
            ->assertOk()->assertJsonPath('data.environment.driver', 'sqlite')->assertJsonPath('data.environment.app_port', 1);
        $this->getJson("/api/projects/{$project->id}/environment")->assertJsonPath('data.saved.app_port', 1)->assertJsonStructure(['data' => ['suggested' => ['commands', 'connection']]]);

        // App only: no database to reach, but QA gets the running app's address.
        $this->putJson("/api/projects/{$project->id}/environment", ['connection' => ['driver' => 'none', 'app_port' => 8090]])->assertOk();
        $section = app(ProjectEnvironment::class)->promptSection($project->fresh());
        $this->assertStringContainsString('http://localhost:8090', $section);
        $this->assertStringContainsString('docker compose up -d --build', $section);
        $this->assertStringNotContainsString('database is reachable', $section);
        $this->assertSame([], app(ProjectEnvironment::class)->agentEnv($project->fresh()));

        $this->deleteJson("/api/projects/{$project->id}/environment")->assertOk();
        $this->assertNull($project->fresh()->environment);
    }
}
