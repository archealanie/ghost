<?php

namespace App\Http\Resources;

use App\Models\Approval;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Approval */
class ApprovalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'work_request_id' => $this->work_request_id,
            'agent_run_id' => $this->agent_run_id,
            'kind' => $this->kind,
            'title' => $this->title,
            'details' => $this->details,
            'payload' => $this->payload,
            'status' => $this->status->value,
            'feedback' => $this->feedback,
            'created_at' => $this->created_at?->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
        ];
    }
}
