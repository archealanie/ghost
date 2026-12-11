<?php

namespace App\Http\Resources;

use App\Models\Agent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Agent */
class AgentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'role' => $this->role,
            'phase' => $this->phase,
            'default_engine' => $this->default_engine,
            'tier' => $this->tier ?? config("ghost.agent_tiers.{$this->key}", 'standard'),
            'enabled' => (bool) ($this->enabled ?? true),
            'auto_engine' => config("ghost.agent_engines.{$this->key}", $this->default_engine),
            'auto_tier' => config("ghost.agent_tiers.{$this->key}", 'standard'),
            'pinned' => $this->tier !== null || $this->default_engine !== config("ghost.agent_engines.{$this->key}", $this->default_engine),
            'instructions' => $this->instructions,
            'runs_count' => $this->whenCounted('runs'),
            'tokens' => $this->when(isset($this->tokens_sum), fn () => (int) $this->tokens_sum),
            'last_run_at' => $this->when(isset($this->last_run_at), fn () => $this->last_run_at),
        ];
    }
}
