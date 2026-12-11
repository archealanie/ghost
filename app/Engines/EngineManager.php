<?php

namespace App\Engines;

use App\Models\AgentRun;
use InvalidArgumentException;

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
            'auth' => $e['auth'],
            'kind' => $e['kind'] ?? 'agent',
            'enabled' => (bool) ($e['enabled'] ?? false),
            'monthly_budget_usd' => $e['monthly_budget_usd'] ?? null,
            'spend_usd' => isset($e['monthly_budget_usd']) ? round($this->monthlySpend($key), 2) : null,
            'tiers' => collect(['deep', 'standard', 'fast'])->mapWithKeys(fn ($t) => [$t => $this->tierModel($key, $t)])->all(),
        ])->values()->all();
    }
}
