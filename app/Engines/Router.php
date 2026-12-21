<?php

namespace App\Engines;

use App\Models\Agent;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Picks engine + tier for one step. First match wins:
 * your override → story front matter → project policy (.aiw/config.yaml) → auto.
 * Auto uses the agent's tier, bumped one level for COMPLEXITY: high or a failed attempt. QA's test step is
 * never bumped: deep QA runs cost several times more, and review already covers the hard cases.
 * A model id you pin on the agent wins over the tier's model, but only on the agent's own engine.
 * Reviewers run on another vendor than the author when one can run; otherwise (all others out of
 * quota, disabled, or the engine was set by you) on the author's vendor rather than failing.
 * Disabled, over-budget, out-of-quota or wrong-kind engines fall through the fallback order (Claude, Codex, Gemini).
 * A fix that keeps failing its checks is escalated (state escalate.<step>_s<n>): another engine on the deep tier.
 * Escalation beats the agent default, story front matter and project policy, never an engine you chose.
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

        $escalated = $request->stateValue('escalate.'.$step['id'].(isset($story['n']) ? '_s'.$story['n'] : ''));
        $yours = in_array($engineReason, ['switched by you', 'set by you', 'manual'], true);
        if (is_array($escalated) && ! empty($escalated['engine']) && ! $yours) {
            [$engine, $engineReason] = [$escalated['engine'], 'escalated: '.($escalated['why'] ?? 'checks keep failing')];
        }

        $tier = $agentOverride['tier'] ?? $overrides['tier'] ?? $story['tier'] ?? $step['tier'] ?? $agentPolicy['tier']
            ?? $agent->tier ?? config("ghost.agent_tiers.{$agent->key}", 'standard');
        $tierReason = 'tier '.$tier;
        $auto = empty($agentOverride['tier']) && empty($overrides['tier']) && empty($story['tier']);
        if (is_array($escalated) && empty($agentOverride['tier']) && empty($overrides['tier'])) {
            // Escalated fixes run on the deepest tier, also when you picked the engine yourself.
            [$tier, $tierReason, $auto] = ['deep', 'tier deep (escalated)', false];
        }
        $bump = match (true) {
            ! $auto => null,
            $agent->key === 'qa' && $mode === 'tests' => null,
            $request->stateValue('complexity') === 'high' => 'complexity high',
            $attempt > 0 => 'retry',
            // The reviewer works on standard and goes deep only where it pays off.
            $agent->key === 'reviewer' && (bool) $request->stateValue('flags.security') => 'security-sensitive',
            $agent->key === 'reviewer' && max([0, ...array_map('intval', (array) $request->stateValue('loops', []))]) >= 2 => 'second failed round',
            default => null,
        };
        if ($bump) {
            $tier = $this->bump($tier);
            $tierReason = "tier $tier (bumped: $bump)";
        }

        // Code review by another vendor than the code's author, unless you chose the engine yourself.
        $chosenByYou = in_array($engineReason, ['switched by you', 'set by you', 'manual', '.aiw/config.yaml'], true)
            || $engine !== config("ghost.agent_engines.{$agent->key}", $engine);
        $sameVendor = null;
        if (($other = $step['other_vendor_than'] ?? null) && ! $chosenByYou) {
            $author = $request->runs()->where('step', $other)->latest('id')->value('engine');
            if ($author && $author === $engine && ! in_array($author, $exclude, true)) {
                $sameVendor = $author;
                $engineReason = "other vendor than $other ($author)";
            }
        }

        $decision = $this->pick($agent, $engine, $engineReason, $tier, $tierReason, $mode, $sameVendor ? [...$exclude, $sameVendor] : $exclude);
        // No other vendor can run (out of quota, disabled): review on the author's vendor rather than fail.
        if (! $decision && $sameVendor) {
            $decision = $this->pick($agent, $engine, "same vendor as $other ($sameVendor): no other vendor available", $tier, $tierReason, $mode, $exclude);
        }
        if ($decision) {
            return $decision;
        }

        $quota = collect($this->engines->keys())->map(fn ($k) => ($b = $this->engines->outOfQuota($k)) ? "$k until ".$b['until'] : null)->filter();
        throw new NoEngineAvailable("No engine can run the {$step['id']} step."
            .($quota->isNotEmpty() ? ' Out of quota: '.$quota->implode(', ').'. Continue the run after that, or enable another engine in Settings.' : ' Enable one in Settings or check the health check.'));
    }

    private function pick(Agent $agent, string $engine, string $engineReason, string $tier, string $tierReason, string $mode, array $exclude): ?RouteDecision
    {
        $candidates = array_values(array_unique([$engine, ...config('ghost.fallback_order', []), ...$this->engines->keys()]));
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $exclude, true) || ! $this->usable($candidate, $mode, $tier)) {
                continue;
            }
            $model = $this->engines->tierModel($candidate, $tier);
            $pinned = $agent->model && $candidate === $agent->default_engine;
            $why = $candidate === $engine ? $engineReason : "fallback from $engine".($this->engines->outOfQuota($engine) ? ' (out of quota)' : '');

            return new RouteDecision(
                engine: $candidate,
                tier: $tier,
                model: $pinned ? $agent->model : ($model['model'] ?? null),
                effort: $model['effort'] ?? null,
                reason: $why.', '.($pinned ? "model {$agent->model} set by you" : $tierReason),
            );
        }

        return null;
    }

    private function usable(string $engine, string $mode, string $tier): bool
    {
        if (! config("ghost.engines.$engine") || ! $this->engines->enabled($engine) || $this->engines->overBudget($engine) || $this->engines->outOfQuota($engine)) {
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
