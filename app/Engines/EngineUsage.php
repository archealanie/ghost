<?php

namespace App\Engines;

use App\Models\AgentRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Plan usage windows for subscription engines (Claude's 5-hour session and weekly limits, Codex's
 * primary and secondary windows), as the CLI itself reports them while it runs, plus what Ghost used
 * in each window. The CLI's numbers are account-wide: they include use outside Ghost.
 */
class EngineUsage
{
    /** Window length in hours, by window key. */
    public const WINDOWS = ['five_hour' => 5, 'seven_day' => 168, 'thirty_day' => 720];

    /** Windows listed before the CLI has reported any (their Ghost run counts still show). */
    private const DEFAULT_WINDOWS = ['five_hour', 'seven_day'];

    /**
     * @param  array<string, array{used: ?float, resets_at: ?int, status: ?string, minutes?: ?int}>  $windows  used: 0..1, resets_at: unix time
     */
    public function record(string $engine, array $windows): void
    {
        if ($windows === []) {
            return;
        }
        // Keep windows the plan still has; drop the ones a plan change left behind (no reset in the future).
        $previous = array_filter(
            Cache::get($this->key($engine))['windows'] ?? [],
            fn ($w) => isset($w['resets_at']) && $w['resets_at'] > now()->timestamp,
        );
        Cache::forever($this->key($engine), [
            'updated_at' => now()->toIso8601String(),
            'windows' => array_merge($previous, $windows),
        ]);
    }

    /** @return array{updated_at: ?string, windows: list<array>} */
    public function summary(string $engine): array
    {
        $cached = Cache::get($this->key($engine));
        $windows = [];
        // Once the CLI has reported its windows, show those (a Codex free plan has one 30-day window, no 5-hour one).
        $keys = ! empty($cached['windows']) ? array_keys($cached['windows']) : self::DEFAULT_WINDOWS;
        foreach ($keys as $key) {
            $limit = $cached['windows'][$key] ?? null;
            $hours = isset($limit['minutes']) ? $limit['minutes'] / 60 : (self::WINDOWS[$key] ?? (str_starts_with($key, 'seven_day') ? 168 : 5));
            $resets = isset($limit['resets_at']) ? CarbonImmutable::createFromTimestamp($limit['resets_at']) : null;
            // A reset in the past means a fresh window: the CLI's percentage no longer applies.
            if ($resets && $resets->isPast()) {
                $limit = null;
                $resets = null;
            }
            $from = $resets ? $resets->subMinutes((int) round($hours * 60)) : now()->subMinutes((int) round($hours * 60));
            $runs = AgentRun::where('engine', $engine)->where('created_at', '>=', $from);

            $windows[] = [
                'key' => $key,
                'hours' => $hours,
                'used_pct' => isset($limit['used']) ? round($limit['used'] * 100, 1) : null,
                'status' => $limit['status'] ?? null,
                'resets_at' => $resets?->toIso8601String(),
                'runs' => (clone $runs)->count(),
                'tokens' => (int) (clone $runs)->selectRaw('COALESCE(SUM(tokens_in + tokens_out), 0) as t')->value('t'),
            ];
        }

        return ['updated_at' => $cached['updated_at'] ?? null, 'windows' => $windows];
    }

    private function key(string $engine): string
    {
        return "ghost:engine-limits:$engine";
    }
}
