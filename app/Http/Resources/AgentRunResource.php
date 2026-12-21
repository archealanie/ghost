<?php

namespace App\Http\Resources;

use App\Models\AgentRun;
use App\Services\ReviewFindings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AgentRun */
class AgentRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'work_request_id' => $this->work_request_id,
            'agent_key' => $this->whenLoaded('agent', fn () => $this->agent->key),
            'agent_name' => $this->whenLoaded('agent', fn () => $this->agent->name),
            'step' => $this->step,
            'story' => $this->story,
            'engine' => $this->engine,
            'model' => $this->model,
            'tier' => $this->tier,
            'artifact' => $this->artifact,
            'cost_usd' => $this->cost_usd,
            'status' => $this->status->value,
            'verdict' => ReviewFindings::isRound($this->step, $this->status) ? ReviewFindings::outcome($this->status, $this->verdict) : null,
            'findings' => $this->findings,
            'output' => $this->output,
            'tokens_in' => $this->tokens_in,
            'tokens_cached' => $this->tokens_cached,
            'tokens_out' => $this->tokens_out,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
