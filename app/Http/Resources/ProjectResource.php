<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Project */
class ProjectResource extends JsonResource
{
    private function memoryFileCount(): int
    {
        $dir = $this->memoryPath();
        if (! is_dir($dir)) {
            return 0;
        }

        return collect(\Illuminate\Support\Facades\File::allFiles($dir))->filter(fn ($f) => $f->getExtension() === 'md')->count();
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'path' => $this->path,
            'default_engine' => $this->default_engine,
            'stack' => $this->stack ?? [],
            'kind' => $this->kind,
            'onboarded_at' => $this->onboarded_at?->toIso8601String(),
            'trusted' => $this->trusted_at !== null,
            'runs_count' => $this->whenCounted('workRequests'),
            'memory_files' => $this->memoryFileCount(),
            'latest_request' => $this->whenLoaded('latestRequest', fn () => $this->latestRequest ? [
                'title' => $this->latestRequest->title,
                'type' => $this->latestRequest->type->value,
                'status' => $this->latestRequest->status->value,
                'current_step' => $this->latestRequest->current_step,
                'pending_approvals' => $this->latestRequest->pending_approvals_count ?? 0,
                'updated_at' => $this->latestRequest->updated_at?->toIso8601String(),
            ] : null),
        ];
    }
}
