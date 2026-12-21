<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/ghost-test-'.uniqid();
        File::ensureDirectoryExists($this->root.'/shop');
        File::put($this->root.'/shop/composer.json', json_encode(['require' => ['laravel/framework' => '^13.0']]));
        File::put($this->root.'/shop/package.json', json_encode(['devDependencies' => ['vue' => '^3', 'tailwindcss' => '^4']]));
        config(['ghost.projects_roots' => [$this->root]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_it_onboards_a_folder_and_seeds_aiw_memory(): void
    {
        $this->postJson('/api/projects', ['path' => $this->root.'/shop'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'shop')
            ->assertJsonPath('data.stack', ['laravel', 'vue', 'tailwind']);

        $this->assertFileExists($this->root.'/shop/.aiw/project-context.md');
        $this->assertFileExists($this->root.'/shop/.aiw/learnings.md');
        $this->assertFileExists($this->root.'/shop/.aiw/.gitignore');
        $this->assertDirectoryExists($this->root.'/shop/.aiw/adr');
        $this->assertStringContainsString('- laravel', File::get($this->root.'/shop/.aiw/project-context.md'));
        // Managed pointer block for every CLI.
        foreach (['CLAUDE.md', 'AGENTS.md', 'GEMINI.md'] as $file) {
            $this->assertStringContainsString('.aiw/project-context.md', File::get($this->root."/shop/$file"));
        }
    }

    public function test_it_keeps_existing_memory_files(): void
    {
        File::ensureDirectoryExists($this->root.'/shop/.aiw');
        File::put($this->root.'/shop/.aiw/project-context.md', 'mine');
        File::put($this->root.'/shop/CLAUDE.md', "# My rules\n");

        $this->postJson('/api/projects', ['path' => $this->root.'/shop', 'index' => false])->assertCreated();
        $this->postJson('/api/projects', ['path' => $this->root.'/shop', 'index' => false])->assertCreated();

        $this->assertSame('mine', File::get($this->root.'/shop/.aiw/project-context.md'));
        $claude = File::get($this->root.'/shop/CLAUDE.md');
        $this->assertStringStartsWith('# My rules', $claude);
        $this->assertSame(1, substr_count($claude, 'ghost:begin'));
    }

    public function test_aiw_is_hidden_from_git_without_touching_gitignore(): void
    {
        $shop = $this->root.'/shop';
        $this->git($shop, 'init', '-q');
        File::put("$shop/.gitignore", "vendor/\n");
        File::put("$shop/.git/info/exclude", "# mine\nnotes.txt\n");

        $this->postJson('/api/projects', ['path' => $shop, 'index' => false])->assertCreated();
        $this->postJson('/api/projects', ['path' => $shop, 'index' => false])->assertCreated();

        $this->assertStringNotContainsString('.aiw', $this->git($shop, 'status', '--short', '--untracked-files=all'));
        $this->assertSame("vendor/\n", File::get("$shop/.gitignore"));
        $exclude = File::get("$shop/.git/info/exclude");
        $this->assertStringStartsWith("# mine\nnotes.txt\n", $exclude);
        $this->assertSame(1, substr_count($exclude, "\n/.aiw/\n"));
        $this->assertStringContainsString('!/.aiw/', File::get("$shop/.aiw/.geminiignore"));
    }

    public function test_a_commented_out_exclude_line_keeps_aiw_visible_to_git(): void
    {
        $shop = $this->root.'/shop';
        $this->git($shop, 'init', '-q');
        File::put("$shop/.git/info/exclude", "# /.aiw/\n");

        $this->postJson('/api/projects', ['path' => $shop, 'index' => false])->assertCreated();

        $this->assertSame("# /.aiw/\n", File::get("$shop/.git/info/exclude"));
        $this->assertStringContainsString('.aiw/', $this->git($shop, 'status', '--short'));
    }

    public function test_a_folder_without_a_repo_gets_no_git_files(): void
    {
        $this->postJson('/api/projects', ['path' => $this->root.'/shop', 'index' => false])->assertCreated();

        $this->assertDirectoryDoesNotExist($this->root.'/shop/.git');
        $this->assertFileDoesNotExist($this->root.'/shop/.aiw/.geminiignore');
    }

    private function git(string $path, string ...$args): string
    {
        return (new Process(['git', '-c', 'safe.directory=*', ...$args], $path))->mustRun()->getOutput();
    }

    public function test_it_rejects_folders_outside_the_projects_root(): void
    {
        $this->postJson('/api/projects', ['path' => sys_get_temp_dir()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');

        $this->postJson('/api/projects', ['path' => $this->root.'/shop/../../'])
            ->assertUnprocessable();
    }

    public function test_browse_starts_at_the_projects_root_and_lists_subfolders(): void
    {
        File::ensureDirectoryExists($this->root.'/api/.git');
        File::ensureDirectoryExists($this->root.'/.hidden');
        File::ensureDirectoryExists($this->root.'/node_modules');
        File::put($this->root.'/notes.txt', 'not a folder');
        $this->postJson('/api/projects', ['path' => $this->root.'/shop', 'index' => false])->assertCreated();

        $root = realpath($this->root);
        $this->getJson('/api/projects/browse')
            ->assertOk()
            ->assertJsonPath('data.path', $root)
            ->assertJsonPath('data.parent', null)
            ->assertJsonPath('data.dirs', [
                ['name' => 'api', 'path' => "$root/api", 'git' => true, 'onboarded' => false],
                ['name' => 'shop', 'path' => "$root/shop", 'git' => false, 'onboarded' => true],
            ]);

        $this->getJson('/api/projects/browse?path='.urlencode("$root/shop"))
            ->assertOk()
            ->assertJsonPath('data.path', "$root/shop")
            ->assertJsonPath('data.parent', $root);
    }

    public function test_browse_refuses_folders_outside_the_projects_root(): void
    {
        $this->getJson('/api/projects/browse?path='.urlencode($this->root.'/..'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');

        $this->getJson('/api/projects/browse?path='.urlencode($this->root.'/nope'))
            ->assertUnprocessable();
    }

    public function test_browse_hides_symlinks_that_leave_the_projects_root(): void
    {
        $outside = sys_get_temp_dir().'/ghost-outside-'.uniqid();
        File::ensureDirectoryExists($outside);
        symlink($outside, $this->root.'/escape');

        try {
            $names = collect($this->getJson('/api/projects/browse')->assertOk()->json('data.dirs'))->pluck('name');
            $this->assertNotContains('escape', $names);
        } finally {
            File::deleteDirectory($outside);
        }
    }

    public function test_it_rejects_missing_folders(): void
    {
        $this->postJson('/api/projects', ['path' => $this->root.'/nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');
    }

    public function test_a_second_root_such_as_the_playground_is_listed_next_to_the_projects_root(): void
    {
        $playground = sys_get_temp_dir().'/ghost-playground-'.uniqid();
        File::ensureDirectoryExists($playground.'/try-ghost');
        config(['ghost.projects_roots' => [$this->root, $playground]]);

        try {
            $roots = $this->getJson('/api/projects/browse')->assertOk()->assertJsonPath('data.path', null)->json('data.dirs');
            $this->assertSame([realpath($this->root), realpath($playground)], array_column($roots, 'path'));

            $this->getJson('/api/projects/browse?path='.urlencode($playground))
                ->assertOk()
                ->assertJsonPath('data.parent', '')
                ->assertJsonPath('data.dirs.0.name', 'try-ghost');
        } finally {
            File::deleteDirectory($playground);
        }
    }

    public function test_new_folder_is_made_inside_a_root_with_a_plain_name_only(): void
    {
        $this->postJson('/api/projects/folders', ['parent' => $this->root, 'name' => 'test-app_1'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'test-app_1')
            ->assertJsonPath('data.path', realpath($this->root).'/test-app_1');
        $this->assertDirectoryExists($this->root.'/test-app_1');

        $this->postJson('/api/projects/folders', ['parent' => $this->root, 'name' => 'test-app_1'])->assertJsonValidationErrors('name');
        foreach (['../escape', '.hidden', 'a/b', ''] as $bad) {
            $this->postJson('/api/projects/folders', ['parent' => $this->root, 'name' => $bad])->assertJsonValidationErrors('name');
        }
        $this->postJson('/api/projects/folders', ['parent' => sys_get_temp_dir(), 'name' => 'outside'])->assertJsonValidationErrors('path');
        $this->assertDirectoryDoesNotExist(sys_get_temp_dir().'/outside');
    }
}
