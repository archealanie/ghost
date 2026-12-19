<?php

namespace App\Http\Resources;

use App\Models\Project;
use App\Services\ProjectEnvironment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\File;

/** @mixin Project */
class ProjectResource extends JsonResource
{
    private function memoryFileCount(): int
    {
        $dir = $this->memoryPath();
        if (! is_dir($dir)) {
            return 0;
        }

        return collect(File::allFiles($dir))->filter(fn ($f) => $f->getExtension() === 'md')->count();
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'path' => $this->path,
            'default_engine' => $this->default_engine,
            'default_phases' => $this->default_phases,
            'run_defaults' => $this->run_defaults,
            'suggest_git' => (bool) ($this->suggest_git ?? true),
            'ui_template' => $this->ui_template,
            'stack' => $this->stack ?? [],
            'kind' => $this->kind,
            'onboarded_at' => $this->onboarded_at?->toIso8601String(),
            'trusted' => $this->trusted_at !== null,
            'environment' => ProjectEnvironment::summary($this->environment),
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
