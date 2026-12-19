<?php

namespace App\Http\Resources;

use App\Models\AgentRun;
use App\Services\ReviewFindings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One review round for the Review findings list: no prompt or output (Read loads those).
 *
 * @mixin AgentRun
 */
class ReviewFindingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'work_request_id' => $this->work_request_id,
            'request_title' => $this->workRequest?->title,
            'project_id' => $this->workRequest?->project_id,
            'project_name' => $this->workRequest?->project?->name,
            'round' => $this->getAttribute('round'),
            'step' => $this->step,
            'agent_name' => $this->agent?->name,
            'engine' => $this->engine,
            'model' => $this->model,
            'status' => $this->status->value,
            'verdict' => ReviewFindings::outcome($this->status, $this->verdict),
            'findings' => $this->findings ?? [],
            'reworked_by' => $this->getAttribute('reworked_by'),
            'at' => ($this->finished_at ?? $this->started_at)?->toIso8601String(),
        ];
    }
}
