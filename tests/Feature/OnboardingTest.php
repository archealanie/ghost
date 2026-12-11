<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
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

        $this->assertFileExists($this->root.'/shop/.aiw/context.md');
        $this->assertFileExists($this->root.'/shop/.aiw/learnings.md');
        $this->assertDirectoryExists($this->root.'/shop/.aiw/decisions');
        $this->assertStringContainsString('- laravel', File::get($this->root.'/shop/.aiw/context.md'));
    }

    public function test_it_keeps_existing_memory_files(): void
    {
        File::ensureDirectoryExists($this->root.'/shop/.aiw');
        File::put($this->root.'/shop/.aiw/context.md', 'mine');

        $this->postJson('/api/projects', ['path' => $this->root.'/shop'])->assertCreated();

        $this->assertSame('mine', File::get($this->root.'/shop/.aiw/context.md'));
    }

    public function test_it_rejects_folders_outside_the_projects_root(): void
    {
        $this->postJson('/api/projects', ['path' => sys_get_temp_dir()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');

        $this->postJson('/api/projects', ['path' => $this->root.'/shop/../../'])
            ->assertUnprocessable();
    }

    public function test_it_rejects_missing_folders(): void
    {
        $this->postJson('/api/projects', ['path' => $this->root.'/nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');
    }
}
