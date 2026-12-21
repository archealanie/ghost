<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Registers a local folder as a project and seeds its .aiw/ memory folder.
 * Existing .aiw/ files are never overwritten.
 */
class ProjectOnboarder
{
    public function __construct(
        private ProjectMemory $memory,
        private ProjectIndexer $indexer,
        private GitService $git,
    ) {}

    /** Files that a non-bare `claude -p` run loads without asking. Cloned repos must be trusted first. */
    public const TRUST_FILES = ['.claude/settings.json', '.claude/settings.local.json', '.mcp.json'];

    /**
     * What Ghost sees in a folder before onboarding it.
     *
     * @return array{path: string, kind: string, stack: list<string>, detected: list<array{title: string, detail: string, tone: string}>, trust_required: bool, trust_files: list<string>}
     */
    public function scan(string $path): array
    {
        $real = $this->resolve($path);
        $stack = $this->detectStack($real);
        $kind = $this->detectKind($real);
        $trust = array_values(array_filter(self::TRUST_FILES, fn ($f) => File::exists("$real/$f")));

        $detected = [
            ['title' => $kind === 'greenfield' ? 'Greenfield: empty folder' : 'Brownfield: existing code', 'detail' => $kind === 'greenfield' ? 'New project workflow' : $this->countFiles($real).' source files', 'tone' => 'accent'],
            ['title' => 'Stack', 'detail' => $stack ? implode(', ', $stack) : 'not detected', 'tone' => $stack ? 'green' : 'muted'],
            ['title' => 'Git', 'detail' => in_array('git', $stack, true) ? 'repository found. Ghost never changes git. You branch, commit and push.' : 'not a repo: Ghost works on files only. Tick git init if you want one.', 'tone' => in_array('git', $stack, true) ? 'green' : 'amber'],
            ['title' => 'Memory', 'detail' => File::isDirectory("$real/.aiw") ? '.aiw/ exists, kept as is, hidden from git' : '.aiw/ will be created, hidden from git', 'tone' => 'green'],
        ];
        if ($trust) {
            $detected[] = ['title' => 'Needs trust', 'detail' => implode(', ', $trust), 'tone' => 'amber'];
        }

        return ['path' => $real, 'kind' => $kind, 'stack' => $stack, 'detected' => $detected, 'trust_required' => $trust !== [], 'trust_files' => $trust];
    }

    /**
     * Ghost forgets the project: its requests, run history, approvals, lessons and project-only templates
     * go from the database. Nothing on disk changes: the folder and its .aiw/ memory stay as they are,
     * so onboarding the folder again brings the memory back.
     *
     * @return array{requests: int, runs: int}
     */
    public function remove(Project $project): array
    {
        $counts = [
            'requests' => $project->workRequests()->count(),
            'runs' => $project->workRequests()->withCount('runs')->get()->sum('runs_count'),
        ];
        DB::transaction(fn () => $project->delete()); // requests, runs, events, approvals, lessons cascade

        return $counts;
    }

    public function onboard(string $path, ?string $name = null, string $engine = 'claude', bool $trust = false, bool $gitInit = false): Project
    {
        $scan = $this->scan($path);
        $real = $scan['path'];

        if ($scan['trust_required'] && ! $trust) {
            throw ValidationException::withMessages(['path' => 'This folder has '.implode(', ', $scan['trust_files']).'. Confirm you trust it before onboarding.']);
        }

        if ($gitInit && ! $this->git->isRepo($real)) {
            $this->git->init($real);
            $scan['stack'][] = 'git';
        }
        $stack = $scan['stack'];

        $project = Project::updateOrCreate(['path' => $real], [
            'name' => $name ?: basename($real),
            'kind' => $scan['kind'],
            'default_engine' => $engine,
            'stack' => $stack,
            'trusted_at' => $trust ? now() : null,
        ]);

        $this->memory->seed($project, $stack);
        if ($project->kind === 'brownfield') {
            $this->indexer->index($project);
        }

        $project->forceFill(['onboarded_at' => now()])->save();

        return $project;
    }

    public function resolve(string $path): string
    {
        $real = $this->insideRoots($path);

        if (! is_writable($real)) {
            throw ValidationException::withMessages(['path' => 'Ghost cannot write to that folder. Check HOST_UID/HOST_GID.']);
        }

        return $real;
    }

    /** Folders under GHOST_PROJECTS_ROOT never listed by the picker. */
    private const HIDDEN_DIRS = ['vendor', 'node_modules', 'storage', 'dist', 'build'];

    /**
     * Lists the subfolders of a folder under GHOST_PROJECTS_ROOT for the folder picker.
     * With no path it starts at the single root, or lists the roots when there are several.
     *
     * @return array{path: ?string, parent: ?string, roots: list<string>, dirs: list<array{name: string, path: string, git: bool, onboarded: bool}>}
     */
    public function browse(?string $path = null): array
    {
        $roots = $this->roots();
        if ($path === null || $path === '') {
            if (count($roots) !== 1) {
                return ['path' => null, 'parent' => null, 'roots' => $roots, 'dirs' => array_map(fn ($r) => $this->dirEntry($r, $r), $roots)];
            }
            $path = $roots[0];
        }

        $real = $this->insideRoots($path);
        $onboarded = Project::pluck('path')->flip();
        $dirs = [];
        foreach (File::directories($real) as $dir) {
            $name = basename($dir);
            if (str_starts_with($name, '.') || in_array($name, self::HIDDEN_DIRS, true) || ! is_readable($dir)) {
                continue;
            }
            $realDir = realpath($dir);
            // A symlink pointing outside the roots is not shown.
            if ($realDir === false || $this->rootFor($realDir, $roots) === null) {
                continue;
            }
            $dirs[] = $this->dirEntry($realDir, $name, $onboarded->has($realDir));
        }
        usort($dirs, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $isRoot = in_array($real, $roots, true);

        return [
            'path' => $real,
            'parent' => $isRoot ? (count($roots) > 1 ? '' : null) : dirname($real),
            'roots' => $roots,
            'dirs' => $dirs,
        ];
    }

    /**
     * Folder picker "New folder": creates $name inside $parent (which must be under a projects root).
     *
     * @return array{name: string, path: string, git: bool, onboarded: bool}
     */
    public function makeFolder(string $parent, string $name): array
    {
        $real = $this->insideRoots($parent);
        $target = $real.'/'.$name;

        if (file_exists($target)) {
            throw ValidationException::withMessages(['name' => 'A file or folder with that name already exists here.']);
        }
        if (! is_writable($real) || ! @mkdir($target, 0775)) {
            throw ValidationException::withMessages(['name' => 'Ghost cannot create a folder here. Check HOST_UID/HOST_GID.']);
        }

        return $this->dirEntry(realpath($target), $name);
    }

    /** @return array{name: string, path: string, git: bool, onboarded: bool} */
    private function dirEntry(string $path, string $name, bool $onboarded = false): array
    {
        return ['name' => $name, 'path' => $path, 'git' => File::isDirectory("$path/.git"), 'onboarded' => $onboarded];
    }

    /** The real path of a folder that exists under one of the projects roots. */
    private function insideRoots(string $path): string
    {
        $real = realpath($path);

        if ($real === false || ! is_dir($real)) {
            throw ValidationException::withMessages(['path' => 'That folder does not exist inside the Ghost containers. Is it under GHOST_PROJECTS_ROOT?']);
        }

        if ($this->rootFor($real, $this->roots()) === null) {
            throw ValidationException::withMessages(['path' => 'Folder must be inside GHOST_PROJECTS_ROOT.']);
        }

        return $real;
    }

    /** @return list<string> */
    private function roots(): array
    {
        $roots = array_values(array_unique(array_filter(array_map(fn ($r) => realpath(trim($r)) ?: null, config('ghost.projects_roots', [])))));
        if ($roots === []) {
            throw ValidationException::withMessages(['path' => 'GHOST_PROJECTS_ROOT is not configured.']);
        }

        return $roots;
    }

    /** @param list<string> $roots */
    private function rootFor(string $real, array $roots): ?string
    {
        foreach ($roots as $root) {
            if ($real === $root || str_starts_with($real, rtrim($root, '/').'/')) {
                return $root;
            }
        }

        return null;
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

    public function detectKind(string $path): string
    {
        return $this->countFiles($path, 3) < 3 ? 'greenfield' : 'brownfield';
    }

    private function countFiles(string $path, ?int $stopAt = null): int
    {
        $count = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            fn (\SplFileInfo $f) => ! in_array($f->getFilename(), ['.git', '.aiw', 'vendor', 'node_modules', '.idea', '.vscode', 'storage'], true),
        ));
        foreach ($it as $file) {
            if ($file->isFile() && ! str_starts_with($file->getFilename(), '.')) {
                $count++;
                if ($stopAt !== null && $count >= $stopAt) {
                    break;
                }
            }
        }

        return $count;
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
