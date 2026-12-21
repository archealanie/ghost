<?php

namespace App\Engines;

use App\Models\AgentRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

class EngineManager
{
    /** @var array<string, Engine> */
    private array $resolved = [];

    public function engine(string $key): Engine
    {
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        $config = config("ghost.engines.$key");
        if (! is_array($config) || empty($config['driver'])) {
            throw new InvalidArgumentException("Unknown engine [$key].");
        }

        return $this->resolved[$key] = app()->make($config['driver'], ['config' => $config]);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(config('ghost.engines', []));
    }

    public function enabled(string $key): bool
    {
        return (bool) config("ghost.engines.$key.enabled", false);
    }

    public function kind(string $key): string
    {
        return (string) config("ghost.engines.$key.kind", 'agent');
    }

    /** Spend this calendar month, for per-token engines with a budget cap. */
    public function monthlySpend(string $key): float
    {
        return (float) AgentRun::where('engine', $key)->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd');
    }

    public function overBudget(string $key): bool
    {
        $cap = config("ghost.engines.$key.monthly_budget_usd");

        return $cap !== null && $cap > 0 && $this->monthlySpend($key) >= $cap;
    }

    /**
     * The engine said its plan limit is used up: skip it until the time it gave ("resets 12:40pm (UTC)"),
     * else for 30 minutes. Router::usable reads this, so later steps go straight to another engine.
     */
    public function markOutOfQuota(string $key, string $message): CarbonImmutable
    {
        $until = $this->resetTime($message) ?? CarbonImmutable::now()->addMinutes(30);
        Cache::put($this->quotaKey($key), ['until' => $until->toIso8601String(), 'message' => mb_substr($message, 0, 300)], $until);

        return $until;
    }

    /** @return array{until: string, message: string}|null */
    public function outOfQuota(string $key): ?array
    {
        $block = Cache::get($this->quotaKey($key));

        return is_array($block) && CarbonImmutable::parse($block['until'])->isFuture() ? $block : null;
    }

    /**
     * "resets 12:40pm (UTC)", "resets 3pm", "resets at 14:05 (Asia/Manila)": the next such time.
     * With a date (weekly limits): "resets Dec 23, 3pm (UTC)".
     * Codex: "try again at Jan 12th, 2027 4:01 PM" (worker clock, UTC) or "try again in 2 days 3 hours 5 minutes".
     * Never more than 31 days ahead (Codex free plans reset monthly).
     */
    public function resetTime(string $message): ?CarbonImmutable
    {
        if (preg_match('/try again in\s+((?:\d+\s*(?:days?|hours?|hrs?|minutes?|mins?)[\s,and]*)+)/i', $message, $m)) {
            $at = CarbonImmutable::now();
            preg_match_all('/(\d+)\s*(d|h|m)/i', $m[1], $parts, PREG_SET_ORDER);
            foreach ($parts as [, $n, $unit]) {
                $at = match (strtolower($unit)) {
                    'd' => $at->addDays((int) $n),
                    'h' => $at->addHours((int) $n),
                    default => $at->addMinutes((int) $n),
                };
            }

            return $this->capReset($at);
        }
        if (preg_match('/try again (?:at|on)\s+([A-Z][a-z]+\.?\s+\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4}),?\s+(\d{1,2}:\d{2}\s*(?:am|pm)?)/i', $message, $m)) {
            try {
                return $this->capReset(CarbonImmutable::parse("{$m[1]} {$m[2]} {$m[3]}", getenv('TZ') ?: 'UTC')->utc());
            } catch (Throwable) {
                return null;
            }
        }
        if (preg_match('/resets?\s+(?:on\s+)?([A-Z][a-z]{2,8}\.?\s+\d{1,2})(?:st|nd|rd|th)?(?:,|\s+at)?\s+(\d{1,2}(?::\d{2})?\s*(?:am|pm)|\d{1,2}:\d{2})(?:\s*\(([^)]+)\))?/i', $message, $m)) {
            try {
                $tz = trim($m[3] ?? '') ?: config('ghost.timezone', 'UTC');
                $at = CarbonImmutable::parse("{$m[1]} ".CarbonImmutable::now($tz)->year." {$m[2]}", $tz);

                // Said in December about January.
                return $this->capReset(($at->lt(CarbonImmutable::now()->subMonth()) ? $at->addYear() : $at)->utc());
            } catch (Throwable) {
                return null;
            }
        }
        if (! preg_match('/resets?\s+(?:at\s+)?(\d{1,2})(?::(\d{2}))?\s*(am|pm)?(?:\s*\(([^)]+)\))?/i', $message, $m)) {
            return null;
        }
        try {
            $tz = isset($m[4]) && $m[4] !== '' ? trim($m[4]) : config('ghost.timezone', 'UTC');
            $hour = (int) $m[1] % 24;
            $ampm = strtolower($m[3] ?? '');
            if ($ampm === 'pm' && $hour < 12) {
                $hour += 12;
            } elseif ($ampm === 'am' && $hour === 12) {
                $hour = 0;
            }
            $at = CarbonImmutable::now($tz)->setTime($hour, (int) ($m[2] ?? 0));
            if ($at->gt(CarbonImmutable::now()->subMinutes(5)) && $at->isPast()) {
                // It reset just now, not tomorrow at this time.
                return CarbonImmutable::now()->addMinute()->utc();
            }
            if ($at->isPast()) {
                $at = $at->addDay();
            }

            return $at->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function capReset(CarbonImmutable $at): ?CarbonImmutable
    {
        return $at->isFuture() ? $at->min(CarbonImmutable::now()->addDays(31)) : null;
    }

    /** Engines that can take a file-editing step right now (enabled, agent kind, not out of quota). */
    public function readyAgents(): array
    {
        return array_values(array_filter($this->keys(), fn ($k) => $this->enabled($k) && $this->kind($k) === 'agent' && ! $this->outOfQuota($k) && ! $this->overBudget($k)));
    }

    /** The soonest time an out-of-quota engine comes back, or null when none is out. */
    public function nextQuotaReset(): ?CarbonImmutable
    {
        return collect($this->keys())
            ->map(fn ($k) => $this->enabled($k) ? $this->outOfQuota($k) : null)
            ->filter()
            ->map(fn ($b) => CarbonImmutable::parse($b['until']))
            ->sort()
            ->first();
    }

    /** "claude until Dec 17, 12:40 PM" for each engine out of quota. */
    public function quotaText(): string
    {
        $tz = config('ghost.timezone', 'UTC');

        return collect($this->keys())
            ->map(fn ($k) => ($b = $this->outOfQuota($k)) ? ($this->config($k)['label'] ?? $k).' until '.CarbonImmutable::parse($b['until'])->setTimezone($tz)->format('M j, g:i A') : null)
            ->filter()->implode(', ');
    }

    private function config(string $key): array
    {
        return (array) config("ghost.engines.$key", []);
    }

    private function quotaKey(string $key): string
    {
        return "ghost:engine-out-of-quota:$key";
    }

    /** @return array{model: ?string, effort: ?string}|null null when the engine has no model at that tier */
    public function tierModel(string $engine, string $tier): ?array
    {
        $tiers = config('ghost.tiers', []);
        if (! array_key_exists($engine, $tiers[$tier] ?? [])) {
            return ['model' => null, 'effort' => null];
        }
        $entry = $tiers[$tier][$engine];

        return $entry === null ? null : ['model' => $entry['model'] ?? null, 'effort' => $entry['effort'] ?? null];
    }

    /** @return array<string, string> key => label */
    public function available(): array
    {
        return collect(config('ghost.engines'))->map(fn ($c) => $c['label'])->all();
    }

    /** Engine list for the dashboard, without any secret. */
    public function catalog(): array
    {
        return collect(config('ghost.engines'))->map(fn (array $e, string $key) => [
            'key' => $key,
            'label' => $e['label'],
            // What actually runs: the official CLI (or API) and how Ghost calls it.
            'product' => $e['product'] ?? $e['label'],
            'runs' => $e['runs'] ?? null,
            'auth' => $e['auth'],
            'kind' => $e['kind'] ?? 'agent',
            'enabled' => (bool) ($e['enabled'] ?? false),
            'monthly_budget_usd' => $e['monthly_budget_usd'] ?? null,
            'spend_usd' => isset($e['monthly_budget_usd']) ? round($this->monthlySpend($key), 2) : null,
            // Subscription engines: session and weekly plan windows. API-key engines use the monthly cap instead.
            'usage' => ($e['auth'] ?? '') !== 'API key' ? app(EngineUsage::class)->summary($key) : null,
            // Set when the engine reported its plan limit used up: Ghost skips it until then.
            'out_of_quota' => $this->outOfQuota($key),
            'tiers' => collect(['deep', 'standard', 'fast'])->mapWithKeys(fn ($t) => [$t => $this->tierModel($key, $t)])->all(),
        ])->values()->all();
    }
}
