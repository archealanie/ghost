<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A lesson the Tech Writer proposed. Only approved lessons are written to .aiw/learnings.md. */
class Learning extends Model
{
    protected $fillable = ['project_id', 'work_request_id', 'text', 'status'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function workRequest(): BelongsTo
    {
        return $this->belongsTo(WorkRequest::class);
    }
}
