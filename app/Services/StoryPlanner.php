<?php

namespace App\Services;

use App\Models\WorkRequest;
use Illuminate\Support\Str;

/**
 * Turns the PRD's stories into build stories: each one costs a full implement, review and test
 * round (5 to 8 minutes, several hundred thousand tokens), so many small stories make a slow run.
 *
 * Consecutive stories for the same side (backend or frontend) and the same engine/tier override
 * are merged until there are at most ghost.stories.max of them. The run's token budget is then
 * sized to the number of build stories, unless you set your own budget.
 */
class StoryPlanner
{
    /** The agents a workflow's "developer" step can mean. */
    public const DEVELOPERS = ['backend', 'frontend'];

    public function __construct(private ProjectMemory $memory) {}

    /**
     * The only developer you picked, or null when both may work (then AgentPicker picks per story).
     *
     * @param  list<string>|null  $picked
     */
    public static function onlyDeveloper(?array $picked): ?string
    {
        $picked = array_values(array_intersect(self::DEVELOPERS, $picked ?? []));

        return count($picked) === 1 ? $picked[0] : null;
    }

    /**
     * @param  list<array{n: int, title: string, file: string, security: bool, engine: ?string, tier: ?string}>  $stories
     * @return list<array{n: int, title: string, file: string, security: bool, engine: ?string, tier: ?string, parts: list<int>}>
     */
    public function group(WorkRequest $request, array $stories): array
    {
        $max = (int) config('ghost.stories.max', 8);
        if ($max < 1 || count($stories) <= $max) {
            return array_map(fn ($s) => $s + ['parts' => [$s['n']]], $stories);
        }

        $groups = [];
        for ($size = (int) ceil(count($stories) / $max); $size <= count($stories); $size++) {
            $groups = $this->chunk($request, $stories, $size);
            if (count($groups) <= $max) {
                break;
            }
        }

        $built = [];
        foreach ($groups as $i => $group) {
            $built[] = count($group) === 1
                ? ['n' => $i + 1] + $group[0] + ['parts' => [$group[0]['n']]]
                : $this->merge($request, $i + 1, $group);
        }

        $request->putState(['story_plan' => ['written' => count($stories), 'built' => count($built)]]);

        return $built;
    }

    /**
     * Raise the budget to cover the build stories, only when the request still has the default
     * budget (a budget you typed is left alone).
     */
    public function sizeBudget(WorkRequest $request, int $stories): void
    {
        $default = (int) config('ghost.default_budget_tokens');
        $perStory = (int) config('ghost.stories.budget_per_story', 500000);
        if ($stories < 1 || $perStory < 1 || (int) $request->budget_tokens !== $default) {
            return;
        }
        $needed = $default + $stories * $perStory;
        if ($needed > $request->budget_tokens) {
            $request->forceFill(['budget_tokens' => $needed])->save();
            $request->putState(['story_plan.budget' => ['from' => $default, 'to' => $needed]]);
        }
    }

    /** One line for the plan approval: what Ghost did with the stories and the budget. */
    public function note(WorkRequest $request): string
    {
        $plan = $request->stateValue('story_plan', []);
        $parts = [];
        if (isset($plan['written'], $plan['built'])) {
            $parts[] = "Ghost grouped the PRD's {$plan['written']} stories into {$plan['built']} build stories (same side, in order), so each build round covers more work.";
        }
        if (isset($plan['budget']['to'])) {
            $parts[] = 'Token budget sized to the stories: '.number_format($plan['budget']['to']).' (was '.number_format($plan['budget']['from']).').';
        }

        return $parts ? '> '.implode(' ', $parts)."\n\n" : '';
    }

    /** Consecutive stories, at most $size each, never mixing sides or engine/tier overrides. */
    private function chunk(WorkRequest $request, array $stories, int $size): array
    {
        $groups = [];
        $current = [];
        foreach ($stories as $story) {
            if ($current && (count($current) >= $size || ! $this->fits($request, $current[0], $story))) {
                $groups[] = $current;
                $current = [];
            }
            $current[] = $story;
        }
        if ($current) {
            $groups[] = $current;
        }

        return $groups;
    }

    private function fits(WorkRequest $request, array $first, array $story): bool
    {
        return AgentPicker::builder($request, $first['title']) === AgentPicker::builder($request, $story['title'])
            && ($first['engine'] ?? null) === ($story['engine'] ?? null)
            && ($first['tier'] ?? null) === ($story['tier'] ?? null);
    }

    private function merge(WorkRequest $request, int $n, array $group): array
    {
        $parts = array_column($group, 'n');
        $titles = array_column($group, 'title');
        $file = sprintf('stories/build-%02d.md', $n);

        $body = collect($group)->map(function ($s) use ($request) {
            $text = $this->memory->readRunFile($request, $s['file']);

            // Drop the per-story front matter; the merged file has its own.
            return trim((string) preg_replace('/\A---\R.*?\R---\R/s', '', $text));
        })->implode("\n\n");

        $security = collect($group)->contains('security', true);
        $this->memory->writeRunFile(
            $request,
            $file,
            "Build story $n: PRD stories ".implode(', ', $parts),
            "Do all of these PRD stories in this round. Each keeps its own acceptance criteria.\n\n".$body,
        );

        return [
            'n' => $n,
            'title' => Str::limit(implode(' · ', $titles), 200),
            'file' => $file,
            'security' => $security,
            'engine' => $group[0]['engine'] ?? null,
            'tier' => $group[0]['tier'] ?? null,
            'parts' => $parts,
        ];
    }
}
