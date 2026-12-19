<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Learning;
use App\Models\Project;
use App\Models\WorkRequest;
use Database\Seeders\AgentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Removing a project forgets it in Ghost only: the folder and its .aiw/ memory stay on disk. */
class ProjectRemoveTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AgentSeeder::class);
        $this->dir = sys_get_temp_dir().'/ghost-rm-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/.aiw');
        File::put($this->dir.'/.aiw/project-context.md', '# ctx');
        File::put($this->dir.'/app.php', '<?php');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function project(RequestStatus $status): Project
    {
        $project = Project::create(['name' => 'demo', 'path' => $this->dir, 'kind' => 'brownfield']);
        $request = $project->workRequests()->create(['type' => 'feature', 'title' => 'Export', 'body' => 'Export', 'status' => $status]);
        AgentRun::create(['work_request_id' => $request->id, 'agent_id' => Agent::first()->id, 'step' => 'implement', 'engine' => 'claude', 'prompt' => 'p', 'status' => RunStatus::Succeeded]);
        Learning::create(['project_id' => $project->id, 'work_request_id' => $request->id, 'text' => 'Keep labels in lang files', 'status' => 'pending']);

        return $project;
    }

    public function test_removing_forgets_the_project_and_keeps_the_folder(): void
    {
        $project = $this->project(RequestStatus::Completed);

        $this->deleteJson("/api/projects/{$project->id}")->assertOk()
            ->assertJsonPath('removed.requests', 1)->assertJsonPath('removed.runs', 1);

        $this->assertNull(Project::find($project->id));
        $this->assertSame(0, WorkRequest::count());
        $this->assertSame(0, AgentRun::count());
        $this->assertSame(0, Learning::count());
        $this->assertFileExists($this->dir.'/.aiw/project-context.md');
        $this->assertFileExists($this->dir.'/app.php');
    }

    public function test_a_project_with_a_run_in_progress_is_not_removed(): void
    {
        $project = $this->project(RequestStatus::Paused);

        $this->deleteJson("/api/projects/{$project->id}")->assertUnprocessable()->assertJsonValidationErrors('project');

        $this->assertNotNull(Project::find($project->id));
        $this->assertSame(1, AgentRun::count());
    }
}
