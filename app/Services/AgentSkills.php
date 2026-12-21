<?php

namespace App\Services;

use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;

/**
 * Skills: know-how you give to agents, the same for every project. One folder per skill in Ghost's
 * own skill folder (config ghost.skill_library, see SkillFiles for the format), assigned to agents.
 *
 * A step's prompt lists the skills that are on and assigned to its agent, by name and file; the
 * agent reads one only when the step needs it. Agents can read only their project's folder, so the
 * files are copied into the run's folder (.aiw/runs/<id>/skills/), which works on every engine.
 *
 * A project's own CLI skills (.claude/skills/, .agents/skills/) are not handled here: each CLI
 * finds and loads those itself.
 */
class AgentSkills
{
    private function files(): SkillFiles
    {
        return new SkillFiles((string) config('ghost.skill_library'));
    }

    /** @return list<array> */
    public function all(): array
    {
        return $this->files()->all();
    }

    public function find(string $slug): ?array
    {
        return $this->files()->find($slug);
    }

    public function save(array $data, ?string $slug = null): array
    {
        return $this->files()->save($data, $slug);
    }

    /** Give or take one skill from one agent (the Agents page does this). */
    public function assign(string $slug, string $agentKey, bool $on): ?array
    {
        $skill = $this->find($slug);
        if (! $skill) {
            return null;
        }
        $agents = array_values(array_diff($skill['agents'], [$agentKey]));
        if ($on) {
            $agents[] = $agentKey;
        }

        return $this->save(['agents' => $agents], $slug);
    }

    public function delete(string $slug): bool
    {
        return $this->files()->delete($slug);
    }

    /**
     * Skills this step may need: on, assigned to the agent (developer steps count for both developers).
     * Older skills may still narrow this with request types or keywords in their front matter.
     */
    public function needed(string $agentKey, string $type, string $text): array
    {
        $keys = $agentKey === 'developer' ? ['developer', 'backend', 'frontend'] : [$agentKey];

        return array_values(array_filter($this->all(), fn (array $s) => $s['enabled']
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
    public function promptSection(WorkRequest $request, string $agentKey, string $text): string
    {
        $skills = $this->needed($agentKey, $request->type->value, $text);
        if ($skills === []) {
            return '';
        }
        $lines = array_map(fn (array $s) => "- {$s['name']}: `{$this->copyForRun($request, $s)}`", $skills);

        return "## Your skills\nThe user gave you these skills. Read a skill's file only if this step needs it, then follow it.\n".implode("\n", $lines);
    }

    /** The skill's text in the run's folder, as it is now; returns the path relative to the project. */
    private function copyForRun(WorkRequest $request, array $skill): string
    {
        $file = $request->runDir()."/skills/{$skill['slug']}.md";
        $path = $request->project->memoryPath($file);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $skill['body']."\n");

        return '.aiw/'.$file;
    }
}
