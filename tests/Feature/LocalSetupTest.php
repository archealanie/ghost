<?php

namespace Tests\Feature;

use App\Engines\CliEngine;
use App\Enums\RequestType;
use App\Models\WorkRequest;
use App\Services\ProjectEnvironment;
use App\Services\RequestClassifier;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** "Set up the local environment": DevOps runs Docker, installs, migrates and reports; the report is the run's summary. */
class LocalSetupTest extends WorkflowTestCase
{
    private string $socket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project->update(['kind' => 'brownfield']);
        $this->socket = $this->dir.'-docker.sock';
        File::put($this->socket, '');
        config(['ghost.agent_docker.socket' => $this->socket]);
    }

    protected function tearDown(): void
    {
        File::delete($this->socket);
        parent::tearDown();
    }

    public function test_these_words_ask_for_a_local_setup(): void
    {
        foreach (['Set up local environment', 'setup the local dev environment please', 'Start the dev stack', 'Run the project locally', 'Set up docker and run the migrations'] as $text) {
            $this->assertSame(RequestType::Setup, app(RequestClassifier::class)->classify($this->project, $text), $text);
        }
        foreach (['How do I run the project locally?', 'Add a dev environment banner to the header page with a long description of what it shows'] as $text) {
            $this->assertNotSame(RequestType::Setup, app(RequestClassifier::class)->classify($this->project, $text), $text);
        }
    }

    public function test_devops_sets_it_up_with_docker_and_the_report_ends_the_run(): void
    {
        $report = "## Result\nReady.\n\n## Open the app\nhttp://localhost:8090\n\n## Problems\nNone";
        $this->fakeAgents(['implement' => [$report]]); // the fake matches the setup task as implement

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Set up local environment', 'phase_preset' => 'implement'])->assertCreated()->json('data.id');

        $request = WorkRequest::find($id);
        $this->assertSame(RequestType::Setup, $request->type);
        $this->assertNull($request->phases); // run options are for building
        $this->assertSame(['setup'], $this->steps($id));
        $run = $request->runs()->sole();
        $this->assertSame('devops', $run->agent->key);
        $this->assertStringContainsString('run the migrations and the seeders', $run->prompt);
        $this->assertStringContainsString('You can run Docker', $run->prompt);
        $this->assertSame('completed', $request->status->value);
        $this->assertStringStartsWith($report, $request->summary);
        $this->assertStringContainsString("## Ghost\nCould not connect to the project's database", $request->summary);

        $call = collect($this->calls)->first(fn ($c) => $c['bin'] !== 'git'); // DevOps runs on Codex by default
        $this->assertSame("unix://{$this->socket}", $call['env']['DOCKER_HOST']);
        $this->assertSame('1', $call['env']['GHOST_AGENT_DOCKER']);
    }

    public function test_only_devops_edit_steps_get_docker(): void
    {
        $this->fakeAgents();
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment', 'phases' => ['implement']])->assertCreated();

        $call = collect($this->calls)->firstWhere('bin', 'claude');
        $this->assertArrayNotHasKey('DOCKER_HOST', $call['env']);
        $this->assertStringContainsString('with no Docker and no browser', implode(' ', $call['cmd']));
    }

    public function test_no_socket_means_no_docker_and_the_user_gets_the_commands(): void
    {
        File::delete($this->socket);
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Set up local environment'])->json('data.id');

        $run = WorkRequest::find($id)->runs()->sole();
        $this->assertStringContainsString('Ghost does not run Docker', $run->prompt);
        $this->assertArrayNotHasKey('DOCKER_HOST', collect($this->calls)->first(fn ($c) => $c['bin'] !== 'git')['env']);
    }

    public function test_the_jail_lets_the_agent_reach_the_socket(): void
    {
        config(['ghost.jail.enabled' => true]);

        $cmd = CliEngine::jailed(['claude'], '/projects/todo', false, ['/run/ghost/docker.sock']);

        $this->assertContains('/run/ghost/docker.sock', $cmd);
    }

    public function test_a_working_database_is_connected_after_setup(): void
    {
        $this->mock(ProjectEnvironment::class, function ($mock) {
            $mock->shouldReceive('suggest')->andReturn(['connection' => ['driver' => 'mysql', 'host' => 'host.docker.internal', 'port' => 33061, 'database' => 'app', 'username' => 'app', 'password' => 'x', 'app_port' => 8090]]);
            $mock->shouldReceive('check')->andReturn(['ok' => true, 'message' => 'ok']);
            $mock->shouldReceive('save')->once();
            $mock->shouldReceive('promptSection')->andReturn('');
            $mock->shouldReceive('agentEnv')->andReturn([]);
            $mock->shouldReceive('services')->andReturn([]);
            $mock->shouldReceive('staleNote')->andReturn('');
        });
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Set up local environment'])->json('data.id');

        $this->assertStringContainsString("Connected to the project's database (mysql on port 33061)", WorkRequest::find($id)->summary);
    }
}
