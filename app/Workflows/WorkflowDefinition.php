<?php

namespace App\Workflows;

use App\Services\PhasePresets;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/** A workflow loaded from resources/workflows/<name>.yaml (or a project's .aiw/workflows/<name>.yaml). */
final class WorkflowDefinition
{
    /** @param list<array> $steps */
    private function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly string $track,
        public readonly array $steps,
        public readonly ?string $gate,
    ) {}

    public static function load(string $key, ?string $projectPath = null): self
    {
        if (! preg_match('/^[a-z_]+$/', $key)) {
            throw new InvalidArgumentException("Bad workflow name [$key].");
        }
        $override = $projectPath ? rtrim($projectPath, '/')."/.aiw/workflows/$key.yaml" : null;
        $file = $override && File::exists($override) ? $override : resource_path("workflows/$key.yaml");
        if (! File::exists($file)) {
            throw new InvalidArgumentException("Unknown workflow [$key].");
        }

        $data = Yaml::parseFile($file);
        // `commit` is ignored: Ghost never commits. Older project overrides may still carry it.
        $steps = array_values(array_map(fn (array $s) => array_diff_key($s, ['commit' => true]) + ['mode' => 'read'], $data['steps'] ?? []));
        if ($steps === []) {
            throw new InvalidArgumentException("Workflow [$key] has no steps.");
        }

        // The old final `merge` gate is now the handoff card: nothing merges, you get suggestions.
        $gate = ($data['gate'] ?? null) === 'merge' ? 'handoff' : ($data['gate'] ?? null);

        return new self($key, $data['name'] ?? $key, $data['description'] ?? '', $data['track'] ?? '', $steps, $gate);
    }

    /** @return array<string, self> */
    public static function all(): array
    {
        $out = [];
        foreach (['new_project', 'feature', 'adjustment', 'bugfix', 'onboarding'] as $key) {
            $out[$key] = self::load($key);
        }

        return $out;
    }

    public function step(string $id): array
    {
        foreach ($this->steps as $step) {
            if ($step['id'] === $id) {
                return $step;
            }
        }
        throw new InvalidArgumentException("Workflow [{$this->key}] has no step [$id].");
    }

    public function indexOf(string $id): int
    {
        foreach ($this->steps as $i => $step) {
            if ($step['id'] === $id) {
                return $i;
            }
        }
        throw new InvalidArgumentException("Workflow [{$this->key}] has no step [$id].");
    }

    public function first(): array
    {
        return $this->steps[0];
    }

    /** @return array{0: int, 1: int} first and last index of the per-story block around $i */
    public function storyBlock(int $i): array
    {
        $start = $end = $i;
        while ($start > 0 && ! empty($this->steps[$start - 1]['per_story'])) {
            $start--;
        }
        while ($end < count($this->steps) - 1 && ! empty($this->steps[$end + 1]['per_story'])) {
            $end++;
        }

        return [$start, $end];
    }

    /** Step list for the Live activity screen. */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            'track' => $this->track,
            'gate' => $this->gate,
            'steps' => array_map(fn ($s) => [
                'id' => $s['id'],
                'agent' => $s['agent'],
                'task' => isset($s['task']) ? trim(preg_replace('/\s+/', ' ', (string) $s['task'])) : null,
                'mode' => $s['mode'],
                'gate' => $s['gate'] ?? ($s['verdict']['gate'] ?? null),
                'per_story' => (bool) ($s['per_story'] ?? false),
                'when' => $s['when'] ?? null,
                'tier' => $s['tier'] ?? null,
                'writes' => $s['writes'] ?? null,
                'loop' => isset($s['verdict']) ? $s['verdict']['retry'] : null,
                'reads' => $s['reads'] ?? [],
                'split_stories' => (bool) ($s['split_stories'] ?? false),
                'other_vendor_than' => $s['other_vendor_than'] ?? null,
            ], $this->steps),
            'presets' => $this->presets(),
        ];
    }

    /** @return list<string> */
    public function stepIds(): array
    {
        return array_column($this->steps, 'id');
    }

    /**
     * Run options (built-in and saved) narrowed to this workflow's steps.
     * Options with no step here are left out; steps null = full cycle.
     *
     * @return list<array{key: string, label: string, steps: list<string>|null, saved: bool, id: int|null}>
     */
    public function presets(): array
    {
        $out = [];
        foreach (app(PhasePresets::class)->all() as $key => $preset) {
            $steps = $preset['steps'] === null ? null : array_values(array_intersect($this->stepIds(), $preset['steps']));
            if ($steps === []) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => $preset['label'], 'steps' => $steps, 'saved' => $preset['saved'], 'id' => $preset['id']];
        }

        return $out;
    }
}
