<?php

namespace Tests\Feature;

use App\Models\WorkRequest;
use App\Services\ProjectEnvironment;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\WorkflowTestCase;

/** "Your app is out of date": the app you open was built before the latest code changes. */
class AppFreshnessTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initRepo();
        $this->project->forceFill(['environment' => ['driver' => 'none', 'app_port' => 8090]])->save();
    }

    private function appBuiltSecondsAgo(?int $seconds): void
    {
        Http::fake(['*' => Http::response('', 200, $seconds === null ? [] : ['Last-Modified' => gmdate('D, d M Y H:i:s', time() - $seconds).' GMT'])]);
    }

    public function test_code_changed_after_the_build_means_out_of_date(): void
    {
        $this->appBuiltSecondsAgo(600);
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
        File::put($this->dir.'/README.md', 'docs only'); // docs do not change what the app serves

        $this->getJson("/api/projects/{$this->project->id}/app-freshness")
            ->assertOk()
            ->assertJsonPath('data.stale', true)
            ->assertJsonPath('data.files', ['app/Foo.php'])
            ->assertJsonPath('data.url', 'http://localhost:8090')
            ->assertJsonPath('data.command', "cd {$this->dir}\ndocker compose up -d --build");
    }

    public function test_a_build_newer_than_the_code_is_up_to_date(): void
    {
        File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
        touch($this->dir.'/app/Foo.php', time() - 600);
        $this->appBuiltSecondsAgo(60);

        $this->getJson("/api/projects/{$this->project->id}/app-freshness")->assertJsonPath('data.stale', false);
    }

    public function test_no_build_time_or_no_app_port_means_ghost_cannot_tell(): void
    {
        $this->appBuiltSecondsAgo(null); // e.g. a dev server with live reload
        $this->getJson("/api/projects/{$this->project->id}/app-freshness")->assertJsonPath('data', null);

        $this->project->forceFill(['environment' => null])->save();
        $this->assertNull(app(ProjectEnvironment::class)->freshness($this->project->fresh()));
    }

    public function test_a_run_that_changed_code_says_the_app_needs_a_rebuild(): void
    {
        $this->appBuiltSecondsAgo(600);
        $this->fakeAgents(realGit: true, sideEffect: function (string $step) {
            if ($step === 'implement') {
                File::put($this->dir.'/app/Foo.php', "<?php\n\$label = 'Bar';\n");
            }
        });

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->json('data.id');

        $summary = WorkRequest::find($id)->summary;
        $this->assertStringStartsWith('## Your app is out of date', $summary);
        $this->assertStringContainsString('docker compose up -d --build', $summary);
        $this->assertStringContainsString('docker compose watch', $summary);
    }
}
