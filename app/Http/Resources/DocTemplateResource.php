<?php

namespace App\Http\Resources;

use App\Models\DocTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DocTemplate */
class DocTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'kind' => $this->kind ?? 'document',
            'code' => $this->code,
            'name' => $this->name,
            'use_for' => $this->use_for ?? [],
            'body' => $this->body,
            'images' => $this->images ?? [],
            'source' => $this->source,
            'updated_at' => $this->updated_at,
        ];
    }
}
