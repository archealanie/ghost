<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Registers a local folder as a project and seeds its .aiw/ memory folder.
 * Existing .aiw/ files are never overwritten.
 */
class ProjectOnboarder
{
    public function onboard(string $path, ?string $name = null, string $engine = 'claude'): Project
    {
        $real = $this->resolve($path);

        $stack = $this->detectStack($real);

        $project = Project::updateOrCreate(['path' => $real], [
            'name' => $name ?: basename($real),
            'default_engine' => $engine,
            'stack' => $stack,
        ]);

        $this->seedMemory($project, $stack);

        $project->forceFill(['onboarded_at' => now()])->save();

        return $project;
    }

    public function resolve(string $path): string
    {
        $real = realpath($path);

        if ($real === false || ! is_dir($real)) {
            throw ValidationException::withMessages(['path' => 'That folder does not exist inside the Ghost containers. Is it under GHOST_PROJECTS_ROOT?']);
        }

        $roots = array_filter(array_map(fn ($r) => realpath(trim($r)) ?: null, config('ghost.projects_roots', [])));
        if ($roots === []) {
            throw ValidationException::withMessages(['path' => 'GHOST_PROJECTS_ROOT is not configured.']);
        }

        foreach ($roots as $root) {
            if ($real === $root || str_starts_with($real, rtrim($root, '/').'/')) {
                if (! is_writable($real)) {
                    throw ValidationException::withMessages(['path' => 'Ghost cannot write to that folder. Check HOST_UID/HOST_GID.']);
                }

                return $real;
            }
        }

        throw ValidationException::withMessages(['path' => 'Folder must be inside GHOST_PROJECTS_ROOT.']);
    }

    /** @return list<string> */
    public function detectStack(string $path): array
    {
        $stack = [];
        $composer = $this->json("$path/composer.json");
        $package = $this->json("$path/package.json");
        $deps = array_merge($package['dependencies'] ?? [], $package['devDependencies'] ?? []);

        if (isset($composer['require']['laravel/framework'])) {
            $stack[] = 'laravel';
        } elseif ($composer !== null) {
            $stack[] = 'php';
        }
        if (isset($deps['vue'])) {
            $stack[] = 'vue';
        }
        if (isset($deps['react'])) {
            $stack[] = 'react';
        }
        if (isset($deps['tailwindcss'])) {
            $stack[] = 'tailwind';
        }
        if ($package !== null && ! array_intersect($stack, ['vue', 'react'])) {
            $stack[] = 'node';
        }
        if (File::exists("$path/docker-compose.yml") || File::exists("$path/compose.yaml") || File::exists("$path/Dockerfile")) {
            $stack[] = 'docker';
        }
        if (File::isDirectory("$path/.git")) {
            $stack[] = 'git';
        }

        return $stack;
    }

    private function seedMemory(Project $project, array $stack): void
    {
        File::ensureDirectoryExists($project->memoryPath('decisions'));
        File::ensureDirectoryExists($project->memoryPath('runs'));

        $files = [
            'README.md' => "# Ghost memory\n\nThis folder is Ghost's memory for this project. Agents read it before every task.\nEdit freely. Open it in Obsidian if you like.\n\n- `context.md`: what the project is and its conventions\n- `learnings.md`: lessons you approved after past runs\n- `decisions/`: architecture decision records\n- `runs/`: one summary per completed request\n",
            'context.md' => "# {$project->name}\n\n## Stack\n".implode("\n", array_map(fn ($s) => "- $s", $stack ?: ['unknown']))."\n\n## Conventions\n- (Ghost's architect fills this in on the first run; correct it here.)\n\n## Commands\n- Tests: \n- Lint: \n",
            'learnings.md' => "# Learnings\n\nApproved lessons from past runs. Agents must follow these.\n",
        ];

        foreach ($files as $file => $contents) {
            $target = $project->memoryPath($file);
            if (! File::exists($target)) {
                File::put($target, $contents);
            }
        }
    }

    private function json(string $file): ?array
    {
        if (! File::exists($file)) {
            return null;
        }
        $data = json_decode(File::get($file), true);

        return is_array($data) ? $data : [];
    }
}
