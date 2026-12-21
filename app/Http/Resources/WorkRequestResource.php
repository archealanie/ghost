<?php

namespace App\Http\Resources;

use App\Models\WorkRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WorkRequest */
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
            'type_label' => $this->type->label(),
            'workflow' => $this->workflow,
            'engine_mode' => $this->engine_mode,
            'gates' => $this->gates,
            'overrides' => $this->overrides,
            'budget_tokens' => $this->budget_tokens,
            'status' => $this->status->value,
            'pause_requested' => (bool) $this->pause_requested,
            'current_step' => $this->current_step,
            // Read-only: where git stood when the run started. Ghost never branches or commits.
            'start_branch' => $this->start_branch,
            'start_head' => $this->start_head,
            'diff_base' => $this->diff_base,
            'phases' => $this->phases,
            'suggest_git' => (bool) $this->suggest_git,
            'findings' => $this->stateValue('findings', []),
            'stories' => $this->stateValue('stories', []),
            // Why the run is paused when Ghost paused it (out of quota, an error); null when you paused it.
            'hold' => $this->stateValue('hold'),
            'story' => (int) $this->stateValue('story', 0),
            'complexity' => $this->stateValue('complexity'),
            'security_sensitive' => (bool) $this->stateValue('flags.security'),
            'messages_pending' => count($this->stateValue('messages', [])),
            'project' => $this->whenLoaded('project', fn () => ['id' => $this->project->id, 'name' => $this->project->name]),
            'runs_count' => $this->whenCounted('runs'),
            'tokens' => $this->when(isset($this->tokens_in_sum), fn () => (int) $this->tokens_in_sum + (int) $this->tokens_out_sum),
            'cost_usd' => $this->when(isset($this->cost_sum), fn () => round((float) $this->cost_sum, 2)),
            'summary' => $this->summary,
            'attachments' => $this->attachments ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Oldest first: the pages read the last one as the latest attempt.
            'runs' => AgentRunResource::collection($this->whenLoaded('runs', fn () => $this->runs->sortBy('id')->values())),
            'approvals' => ApprovalResource::collection($this->whenLoaded('approvals', fn () => $this->approvals->sortBy('id')->values())),
        ];
    }
}
