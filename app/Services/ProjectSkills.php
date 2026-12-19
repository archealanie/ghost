<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\File;

/**
 * Skills: know-how an agent gets when a request needs it, one per folder in the project's
 * .aiw/skills/<slug>/SKILL.md (see SkillFiles for the format). Living in .aiw/, skills travel
 * with the project and work on every engine.
 *
 * A step's prompt lists the skills that are on and assigned to its agent, by name and file; the
 * agent reads one only when the step needs it. (Older skills may still narrow this with keywords
 * or request types in their front matter.)
 *
 * Also: the shared library (skills to reuse in any project) and the CLIs' own skills found in the
 * project (.claude/skills/ for Claude Code, .agents/skills/ for Codex), which each CLI loads itself.
 */
class ProjectSkills
{
    public const DIR = 'skills';

    /** The CLIs' own project skill folders: the CLI reads only names and descriptions until it needs one. */
    public const CLI_DIRS = ['claude' => '.claude/skills', 'codex' => '.agents/skills'];

    public function files(Project $project): SkillFiles
    {
        return new SkillFiles($project->memoryPath(self::DIR));
    }

    public function library(): SkillFiles
    {
        return new SkillFiles((string) config('ghost.skill_library', storage_path('app/skill-library')));
    }

    public function all(Project $project): array
    {
        return array_map(fn (array $s) => $s + ['path' => self::path($s['slug'])], $this->files($project)->all());
    }

    public function find(Project $project, string $slug): ?array
    {
        $skill = $this->files($project)->find($slug);

        return $skill ? $skill + ['path' => self::path($slug)] : null;
    }

    public function save(Project $project, array $data, ?string $slug = null): array
    {
        $skill = $this->files($project)->save($data, $slug);

        return $skill + ['path' => self::path($skill['slug'])];
    }

    /** Give or take one skill from one agent (the Agents page does this). */
    public function assign(Project $project, string $slug, string $agentKey, bool $on): ?array
    {
        $skill = $this->find($project, $slug);
        if (! $skill) {
            return null;
        }
        $agents = array_values(array_diff($skill['agents'], [$agentKey]));
        if ($on) {
            $agents[] = $agentKey;
        }

        return $this->save($project, ['agents' => $agents], $slug);
    }

    public function delete(Project $project, string $slug): bool
    {
        return $this->files($project)->delete($slug);
    }

    /** Copy a project skill into the library (replacing a library skill of the same slug). */
    public function share(Project $project, string $slug): ?array
    {
        $skill = $this->files($project)->find($slug);

        return $skill ? $this->library()->put($skill) : null;
    }

    /** Copy a library skill into the project; a project skill of the same slug is replaced. */
    public function import(Project $project, string $slug): ?array
    {
        $skill = $this->library()->find($slug);

        return $skill ? $this->save($project, $skill, $slug) : null;
    }

    /** Write the skill as a native CLI skill too, so Claude Code (and Codex) can load it themselves. */
    public function exportToCli(Project $project, string $slug): ?array
    {
        $skill = $this->files($project)->find($slug);
        if (! $skill) {
            return null;
        }
        $front = "---\nname: {$skill['slug']}\ndescription: ".json_encode($skill['description'] ?: $skill['name'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n---\n\n";
        foreach (self::CLI_DIRS as $dir) {
            $file = rtrim($project->path, '/')."/$dir/{$skill['slug']}/SKILL.md";
            File::ensureDirectoryExists(dirname($file));
            File::put($file, $front."# {$skill['name']}\n\n{$skill['body']}\n");
        }

        return $this->cliSkills($project);
    }

    /**
     * The CLIs' own skills in the project, read-only: name, description, which CLI and where.
     *
     * @return list<array{cli: string, slug: string, name: string, description: string, path: string}>
     */
    public function cliSkills(Project $project): array
    {
        $found = [];
        foreach (self::CLI_DIRS as $cli => $dir) {
            $root = rtrim($project->path, '/')."/$dir";
            foreach (File::isDirectory($root) ? File::directories($root) : [] as $folder) {
                $file = "$folder/SKILL.md";
                if (! File::isFile($file)) {
                    continue;
                }
                $skill = SkillFiles::parse(basename($folder), (string) File::get($file));
                $found[] = ['cli' => $cli, 'slug' => $skill['slug'], 'name' => $skill['name'], 'description' => $skill['description'], 'path' => "$dir/{$skill['slug']}/SKILL.md"];
            }
        }

        return $found;
    }

    /**
     * Skills this step needs: on, assigned to the agent (developer steps count for both developers),
     * made for the request type, and with a keyword the request mentions (or no keywords).
     */
    public function needed(Project $project, string $agentKey, string $type, string $text): array
    {
        $keys = $agentKey === 'developer' ? ['developer', 'backend', 'frontend'] : [$agentKey];

        return array_values(array_filter($this->all($project), fn (array $s) => $s['enabled']
            && array_intersect($keys, $s['agents'])
            && ($s['types'] === [] || in_array($type, $s['types'], true))
            && self::mentions($text, $s['keywords'])));
    }

    /** No keywords: always. Otherwise a keyword at the start of a word ("migration" also finds "migrations"). */
    public static function mentions(string $text, array $keywords): bool
    {
        if ($keywords === []) {
            return true;
        }
        foreach ($keywords as $word) {
            if ($word !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'/iu', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The agent's skills for its prompt: names and files only, never the text. The agent opens a
     * skill only when the step needs it, so a skill that is not needed is never read.
     */
    public function promptSection(Project $project, string $agentKey, string $type, string $text): string
    {
        $skills = $this->needed($project, $agentKey, $type, $text);
        if ($skills === []) {
            return '';
        }
        $lines = array_map(fn (array $s) => "- {$s['name']}: `{$s['path']}`", $skills);

        return "## Your skills\nThe user gave you these skills for this project. Read a skill's file only if this step needs it, then follow it.\n".implode("\n", $lines);
    }

    private static function path(string $slug): string
    {
        return '.aiw/'.self::DIR."/$slug/SKILL.md";
    }
}
