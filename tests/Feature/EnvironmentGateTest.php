<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Approval;
use App\Models\WorkRequest;
use App\Services\ProjectEnvironment;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Support\WorkflowTestCase;

/**
 * New projects: after DevOps scaffolds, Ghost asks you to start Docker and connect the database
 * (it never runs Docker), and whether you will commit through its git suggestions.
 */
class EnvironmentGateTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ghost.reserved_ports' => [8080, 8081, 5173, 3327]]);
        File::put($this->dir.'/.env', "DB_CONNECTION=mysql\nDB_HOST=mysql\nDB_DATABASE=todos\nDB_USERNAME=todos\nDB_PASSWORD=secret\nFORWARD_DB_PORT=33070\n");
        File::put($this->dir.'/compose.yaml', "services:\n  app:\n    build: .\n  mysql:\n    image: mysql:8.4\n    ports:\n      - \"127.0.0.1:\${FORWARD_DB_PORT:-33061}:3306\"\n");
        File::put($this->dir.'/artisan', '<?php');
    }

    private function newProject(array $extra = []): int
    {
        $this->fakeAgents();

        return $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'A to-do app', 'type' => 'new_project', 'phases' => ['scaffold', 'implement']] + $extra)
            ->assertCreated()->json('data.id');
    }

    private function decideEnvironment(array $body): TestResponse
    {
        $approval = Approval::where('kind', 'environment')->where('status', 'pending')->sole();

        return $this->postJson("/api/approvals/{$approval->id}/decision", $body);
    }

    public function test_after_scaffold_ghost_asks_to_start_docker_with_the_connection_prefilled(): void
    {
        $id = $this->newProject();

        $this->assertSame(['scaffold'], $this->steps($id));
        $this->assertSame(RequestStatus::NeedsApproval, WorkRequest::find($id)->status);
        $this->assertStringContainsString('Ghost already uses these host ports: 8080, 8081, 5173, 3327', WorkRequest::find($id)->runs()->sole()->prompt);

        $card = Approval::where('kind', 'environment')->sole();
        $this->assertSame('Set up Docker and the database', $card->title);
        $this->assertSame('compose.yaml', $card->payload['compose']);
        $this->assertTrue($card->payload['published']);
        $this->assertStringContainsString('docker compose up -d', $card->payload['commands']);
        $this->assertStringContainsString('docker compose exec app php artisan migrate', $card->payload['commands']);
        // The port compose publishes (from the project's .env), on the host the worker reaches.
        $this->assertSame(['driver' => 'mysql', 'host' => 'host.docker.internal', 'port' => 33070, 'database' => 'todos', 'username' => 'todos', 'password' => 'secret', 'app_port' => null], $card->payload['connection']);
        $this->assertTrue($card->payload['commit']);
    }

    public function test_devops_start_commands_are_used_when_given(): void
    {
        $this->fakeAgents(['implement' => ["Scaffolded.\n\n## Start the environment\n```bash\nmake up\nmake migrate\n```\n"]]);
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'A to-do app', 'type' => 'new_project', 'phases' => ['scaffold']])->assertCreated();

        $this->assertSame("make up\nmake migrate", Approval::where('kind', 'environment')->sole()->payload['commands']);
    }

    public function test_a_failed_connection_decides_nothing(): void
    {
        $id = $this->newProject();

        $this->decideEnvironment(['approved' => true, 'connection' => ['driver' => 'mysql', 'host' => 'mysql', 'port' => 3306, 'database' => 'todos']])
            ->assertUnprocessable()->assertJsonPath('errors.connection.0', '"mysql" is Ghost\'s own service. Use host.docker.internal and the port your project publishes.');
        $this->decideEnvironment(['approved' => true, 'connection' => ['driver' => 'mysql', 'host' => 'host.docker.internal', 'port' => 3327, 'database' => 'todos']])
            ->assertUnprocessable()->assertJsonPath('errors.connection.0', "Port 3327 belongs to Ghost. Publish your project's database on another port.");

        $this->assertSame('pending', Approval::where('kind', 'environment')->sole()->status->value);
        $this->assertSame(['scaffold'], $this->steps($id));
        $this->assertNull($this->project->fresh()->environment);
    }

    public function test_connect_saves_the_environment_and_agents_are_told_about_it(): void
    {
        $id = $this->newProject();

        $this->decideEnvironment(['approved' => true, 'connection' => ['driver' => 'sqlite'], 'commit' => false])->assertOk();

        $this->assertSame(['scaffold', 'implement'], $this->steps($id));
        $this->assertSame('sqlite', $this->project->fresh()->environment['driver']);
        $this->assertFalse(WorkRequest::find($id)->suggest_git);
        $this->assertStringContainsString('## Project environment', WorkRequest::find($id)->runs()->where('step', 'implement')->sole()->prompt);
    }

    public function test_agents_get_the_project_database_host_never_ghosts(): void
    {
        $this->project->forceFill(['environment' => ['driver' => 'mysql', 'host' => '10.1.2.3', 'port' => 33070, 'database' => 'todos', 'username' => 'todos', 'password' => 'secret']])->save();
        $this->fakeAgents();

        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix it', 'type' => 'bugfix', 'phases' => ['implement']])->assertCreated();

        $env = collect($this->calls)->firstWhere('bin', 'claude')['env'] ?? collect($this->calls)->first(fn ($c) => $c['bin'] !== 'git')['env'];
        $this->assertSame('10.1.2.3', $env['DB_HOST']);
        $this->assertSame('33070', $env['DB_PORT']);
        // Only where the database is: tests keep choosing their own connection and database.
        $this->assertArrayNotHasKey('DB_PASSWORD', array_filter($env));
        $this->assertArrayNotHasKey('DB_DATABASE', array_filter($env));

        // The password is stored encrypted and never sent to the dashboard.
        $this->assertStringNotContainsString('secret', (string) $this->project->getRawOriginal('environment'));
        $this->getJson('/api/projects')->assertJsonPath('data.0.environment.port', 33070)->assertJsonMissingPath('data.0.environment.password');
    }

    public function test_skip_goes_on_without_a_database_and_feedback_sends_it_back_to_devops(): void
    {
        $id = $this->newProject();
        $this->decideEnvironment(['approved' => false, 'feedback' => 'docker compose up fails: port 8080 is taken'])->assertOk();

        $this->assertSame(['scaffold', 'scaffold'], $this->steps($id));
        $this->assertStringContainsString('port 8080 is taken', WorkRequest::find($id)->runs()->orderByDesc('id')->first()->prompt);

        $this->decideEnvironment(['approved' => false])->assertOk();
        // Then the run goes on as usual (the last run writes the git suggestions: no docs step picked).
        $this->assertSame(['scaffold', 'scaffold', 'implement', 'handoff'], $this->steps($id));
        $this->assertNull($this->project->fresh()->environment);
    }

    public function test_test_connection_endpoint_checks_without_saving(): void
    {
        $this->postJson("/api/projects/{$this->project->id}/environment/check", ['connection' => ['driver' => 'mysql', 'host' => 'redis', 'port' => 6379, 'database' => 'x']])
            ->assertOk()->assertJsonPath('data.ok', false);
        $this->postJson("/api/projects/{$this->project->id}/environment/check", ['connection' => ['driver' => 'sqlite']])
            ->assertOk()->assertJsonPath('data.ok', true);
        $this->postJson("/api/projects/{$this->project->id}/environment/check", ['connection' => ['driver' => 'oracle']])->assertUnprocessable();
        $this->assertNull($this->project->fresh()->environment);
    }

    public function test_reserved_ports_come_from_config(): void
    {
        $this->assertSame([8080, 8081, 5173, 3327], ProjectEnvironment::reservedPorts());
    }
}
