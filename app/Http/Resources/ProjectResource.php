<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Project */
class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'path' => $this->path,
            'default_engine' => $this->default_engine,
            'stack' => $this->stack ?? [],
            'onboarded_at' => $this->onboarded_at?->toIso8601String(),
        ];
    }
}
