<?php

namespace App\Http\Resources;

use App\Models\Agent;
use App\Services\AgentDefaults;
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
            'model' => $this->model,
            'enabled' => (bool) ($this->enabled ?? true),
            'auto_engine' => config("ghost.agent_engines.{$this->key}", $this->default_engine),
            'auto_tier' => config("ghost.agent_tiers.{$this->key}", 'standard'),
            'pinned' => $this->tier !== null || $this->model !== null || $this->default_engine !== config("ghost.agent_engines.{$this->key}", $this->default_engine),
            'instructions' => $this->instructions,
            // For the editor: what "Reset to default" gives back, and whether you changed it.
            'default' => ($d = AgentDefaults::for($this->key)) ? ['name' => $d['name'], 'role' => $d['role'], 'instructions' => $d['instructions']] : null,
            'customized' => ($d = AgentDefaults::for($this->key)) !== null
                && (trim((string) $this->instructions) !== trim($d['instructions']) || $this->name !== $d['name'] || $this->role !== $d['role']),
            'runs_count' => $this->whenCounted('runs'),
            'tokens' => $this->when(isset($this->tokens_sum), fn () => (int) $this->tokens_sum),
            'last_run_at' => $this->when(isset($this->last_run_at), fn () => $this->last_run_at),
        ];
    }
}
