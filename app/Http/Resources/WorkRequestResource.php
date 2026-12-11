<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\WorkRequest */
class WorkRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'type' => $this->type->value,
            'title' => $this->title,
            'body' => $this->body,
            'engine_mode' => $this->engine_mode,
            'status' => $this->status->value,
            'current_step' => $this->current_step,
            'summary' => $this->summary,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'runs' => AgentRunResource::collection($this->whenLoaded('runs')),
            'approvals' => ApprovalResource::collection($this->whenLoaded('approvals')),
        ];
    }
}
