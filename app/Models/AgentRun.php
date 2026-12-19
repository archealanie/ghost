<?php

namespace App\Models;

use App\Enums\RunStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentRun extends Model
{
    use HasFactory;

    protected $fillable = [
        'work_request_id', 'agent_id', 'step', 'story', 'engine', 'model', 'tier', 'session_id', 'pid', 'status', 'verdict', 'findings', 'prompt', 'output',
        'artifact', 'exit_code', 'tokens_in', 'tokens_cached', 'tokens_out', 'cost_usd', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cost_usd' => 'float',
            'findings' => 'array',
        ];
    }

    public function workRequest(): BelongsTo
    {
        return $this->belongsTo(WorkRequest::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(RunEvent::class);
    }
}
