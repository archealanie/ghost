<?php

namespace App\Http\Resources;

use App\Models\RunEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RunEvent */
class RunEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'run_id' => $this->agent_run_id,
            'agent_key' => $this->run?->agent?->key,
            'agent_name' => $this->run?->agent?->name,
            'engine' => $this->run?->engine,
            'step' => $this->run?->step,
            'type' => $this->type,
            'payload' => $this->payload,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
