<?php

namespace App\Services;

use App\Models\PhasePreset;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Run options ("Which phases run"): the built-in ones from config/ghost.php plus the ones you saved.
 * Saved options are global; each workflow keeps only the steps it has.
 */
class PhasePresets
{
    public const SAVED_PREFIX = 'saved_';

    /** @return array<string, array{label: string, steps: list<string>|null, developers: list<string>|null, saved: bool, id: int|null}> */
    public function all(): array
    {
        $out = [];
        foreach (config('ghost.phase_presets', []) as $key => $preset) {
            $out[$key] = ['label' => $preset['label'], 'steps' => $preset['steps'], 'developers' => null, 'saved' => false, 'id' => null,
                // Quick fix: QA also looks at the diff (no separate review).
                'quick' => (bool) ($preset['quick'] ?? false)];
        }
        foreach (PhasePreset::query()->orderBy('id')->get() as $preset) {
            $out[$preset->key] = ['label' => $preset->label, 'steps' => $preset->steps, 'developers' => $preset->developers, 'saved' => true, 'id' => $preset->id];
        }

        return $out;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    /** @return array{label: string, steps: list<string>|null, developers: list<string>|null, saved: bool, id: int|null}|null */
    public function get(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /** @return list<array{key: string, label: string, steps: list<string>|null, developers: list<string>|null, saved: bool, id: int|null}> */
    public function list(): array
    {
        return collect($this->all())->map(fn ($p, $key) => ['key' => $key, ...$p])->values()->all();
    }

    /**
     * @param  list<string>  $steps
     * @param  list<string>|null  $developers
     */
    public function create(string $label, array $steps, ?array $developers = null): PhasePreset
    {
        $this->assertUniqueLabel($label);

        return DB::transaction(function () use ($label, $steps, $developers) {
            $preset = PhasePreset::create(['label' => $label, 'steps' => array_values(array_unique($steps)), 'developers' => $this->onlyOne($developers)]);
            $preset->forceFill(['key' => self::SAVED_PREFIX.$preset->id])->save();

            return $preset;
        });
    }

    public function rename(PhasePreset $preset, string $label): PhasePreset
    {
        return $this->update($preset, $label);
    }

    /**
     * Rename it, or change its steps (with who builds them), or both. Requests already sent keep the steps they ran with;
     * projects that remember this option get the new steps on their next request.
     *
     * @param  list<string>|null  $steps
     * @param  list<string>|null  $developers  used only together with $steps; null = both
     */
    public function update(PhasePreset $preset, ?string $label = null, ?array $steps = null, ?array $developers = null): PhasePreset
    {
        if ($label !== null) {
            $this->assertUniqueLabel($label, $preset->id);
            $preset->label = $label;
        }
        if ($steps !== null) {
            $preset->steps = array_values(array_unique($steps));
            $preset->developers = $this->onlyOne($developers);
        }
        $preset->save();

        return $preset;
    }

    /** Projects that used it as their remembered choice go back to the full cycle. */
    public function delete(PhasePreset $preset): void
    {
        DB::transaction(function () use ($preset) {
            Project::query()->whereNotNull('default_phases')->get()
                ->filter(fn (Project $p) => ($p->default_phases['preset'] ?? null) === $preset->key)
                ->each(fn (Project $p) => $p->forceFill(['default_phases' => null])->save());
            $preset->delete();
        });
    }

    /** Only a single developer is worth keeping: both is the normal case, where Ghost picks per story. */
    private function onlyOne(?array $developers): ?array
    {
        $only = StoryPlanner::onlyDeveloper($developers);

        return $only === null ? null : [$only];
    }

    private function assertUniqueLabel(string $label, ?int $ignoreId = null): void
    {
        $taken = collect($this->all())
            ->reject(fn ($p) => $ignoreId !== null && $p['id'] === $ignoreId)
            ->contains(fn ($p) => mb_strtolower($p['label']) === mb_strtolower($label));
        if ($taken) {
            throw ValidationException::withMessages(['label' => 'There is already a run option with that name.']);
        }
    }
}
