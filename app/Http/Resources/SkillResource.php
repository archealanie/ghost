<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One skill, as App\Services\AgentSkills reads it from Ghost's skill folder (<slug>/SKILL.md). */
class SkillResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'slug' => $this->resource['slug'],
            'name' => $this->resource['name'],
            'description' => $this->resource['description'],
            'agents' => $this->resource['agents'],
            'keywords' => $this->resource['keywords'] ?? [],
            'types' => $this->resource['types'] ?? [],
            'enabled' => $this->resource['enabled'],
            'body' => $this->resource['body'],
        ];
    }
}
