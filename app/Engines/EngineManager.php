<?php

namespace App\Engines;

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

    /** Engine for a workflow step: the request's manual pick, else the routing table, else the agent default. */
    public function forStep(string $step, string $engineMode, string $agentDefault): string
    {
        if ($engineMode !== 'auto' && config("ghost.engines.$engineMode")) {
            return $engineMode;
        }

        return config("ghost.routing.$step") ?? $agentDefault;
    }

    /** @return array<string, string> key => label */
    public function available(): array
    {
        return collect(config('ghost.engines'))->map(fn ($c) => $c['label'])->all();
    }
}
