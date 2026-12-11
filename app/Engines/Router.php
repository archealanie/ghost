<?php

namespace App\Engines;

use App\Models\Agent;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Picks engine + tier for one step. First match wins:
 * your override → story front matter → project policy (.aiw/config.yaml) → auto.
 * Auto uses the agent's tier, bumped one level for COMPLEXITY: high or a failed attempt.
 * Reviewers run on another vendor than the author. Disabled, over-budget or wrong-kind
 * engines fall through the fallback order (Claude, Codex, Gemini).
 */
class Router
{
    private const TIERS = ['fast', 'standard', 'deep'];

    public function __construct(private EngineManager $engines) {}

    /**
     * @param  array  $step  workflow step definition
     * @param  array  $story  story front matter (engine, tier) when the step runs per story
     * @param  list<string>  $exclude  engines that already failed for this step
     */
    public function resolve(WorkRequest $request, array $step, Agent $agent, array $story = [], array $exclude = [], int $attempt = 0): RouteDecision
    {
        $mode = $step['mode'] ?? 'read';
        $policy = $this->policy($request);
        $agentPolicy = $policy['agents'][$agent->key] ?? [];
        $overrides = $request->overrides ?? [];
        $agentOverride = $overrides['agents'][$agent->key] ?? [];

        [$engine, $engineReason] = match (true) {
            ! empty($overrides['engine']) => [$overrides['engine'], 'switched by you'],
            ! empty($agentOverride['engine']) => [$agentOverride['engine'], 'set by you'],
            $request->engine_mode && $request->engine_mode !== 'auto' => [$request->engine_mode, 'manual'],
            ! empty($story['engine']) => [$story['engine'], 'story front matter'],
            ! empty($agentPolicy['engine']) => [$agentPolicy['engine'], '.aiw/config.yaml'],
            default => [$agent->default_engine ?: 'claude', 'agent default'],
        };

        $tier = $agentOverride['tier'] ?? $overrides['tier'] ?? $story['tier'] ?? $step['tier'] ?? $agentPolicy['tier']
            ?? $agent->tier ?? config("ghost.agent_tiers.{$agent->key}", 'standard');
        $tierReason = 'tier '.$tier;
        $auto = empty($agentOverride['tier']) && empty($overrides['tier']) && empty($story['tier']);
        if ($auto && ($request->stateValue('complexity') === 'high' || $attempt > 0)) {
            $tier = $this->bump($tier);
            $tierReason = "tier $tier (bumped: ".($attempt > 0 ? 'retry' : 'complexity high').')';
        }

        // Code review by another vendor than the code's author.
        if ($other = $step['other_vendor_than'] ?? null) {
            $author = $request->runs()->where('step', $other)->latest('id')->value('engine');
            if ($author && $author === $engine) {
                $exclude[] = $author;
                $engineReason = "other vendor than $other ($author)";
            }
        }

        $candidates = array_values(array_unique([$engine, ...config('ghost.fallback_order', []), ...$this->engines->keys()]));
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $exclude, true) || ! $this->usable($candidate, $mode, $tier)) {
                continue;
            }
            $model = $this->engines->tierModel($candidate, $tier);

            return new RouteDecision(
                engine: $candidate,
                tier: $tier,
                model: $model['model'] ?? null,
                effort: $model['effort'] ?? null,
                reason: ($candidate === $engine ? $engineReason : "fallback from $engine").', '.$tierReason,
            );
        }

        throw new RuntimeException("No engine can run the {$step['id']} step. Enable one in Settings or check the health check.");
    }

    private function usable(string $engine, string $mode, string $tier): bool
    {
        if (! config("ghost.engines.$engine") || ! $this->engines->enabled($engine) || $this->engines->overBudget($engine)) {
            return false;
        }
        // Chat engines cannot touch files, so they only take read-only steps.
        if ($this->engines->kind($engine) === 'chat' && $mode !== 'read') {
            return false;
        }

        return $this->engines->tierModel($engine, $tier) !== null;
    }

    private function bump(string $tier): string
    {
        $i = array_search($tier, self::TIERS, true);

        return self::TIERS[min(count(self::TIERS) - 1, ($i === false ? 1 : $i) + 1)];
    }

    /** Project policy from .aiw/config.yaml (optional). */
    public function policy(WorkRequest $request): array
    {
        $file = $request->project->memoryPath('config.yaml');
        if (! File::exists($file)) {
            return [];
        }
        try {
            $data = Yaml::parse(File::get($file));
        } catch (Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }
}
