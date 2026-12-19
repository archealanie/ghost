<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A document template (BRD, FSD, DFS...) or a UI design template the agents follow. */
class DocTemplate extends Model
{
    protected $fillable = ['project_id', 'kind', 'code', 'name', 'use_for', 'body', 'images', 'source'];

    protected function casts(): array
    {
        return ['use_for' => 'array', 'images' => 'array'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
