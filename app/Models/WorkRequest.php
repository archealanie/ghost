<?php

namespace App\Models;

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id', 'type', 'workflow', 'title', 'body', 'engine_mode', 'gates', 'overrides', 'budget_tokens',
        'status', 'pause_requested', 'pending_step', 'pending_feedback', 'current_step', 'branch', 'base_branch', 'summary', 'state',
    ];

    protected function casts(): array
    {
        return [
            'type' => RequestType::class,
            'status' => RequestStatus::class,
            'gates' => 'array',
            'overrides' => 'array',
            'state' => 'array',
            'pause_requested' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AgentRun::class);
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(Approval::class);
    }

    public function learnings(): HasMany
    {
        return $this->hasMany(Learning::class);
    }

    public function stateValue(string $key, mixed $default = null): mixed
    {
        return data_get($this->state ?? [], $key, $default);
    }

    /** Merge keys into the JSON state and save. */
    public function putState(array $values): void
    {
        $state = $this->state ?? [];
        foreach ($values as $key => $value) {
            data_set($state, $key, $value);
        }
        $this->forceFill(['state' => $state])->save();
    }

    public function gateEnabled(string $gate): bool
    {
        return (bool) ($this->gates[$gate] ?? config("ghost.gates.$gate", true));
    }

    public function tokensUsed(): int
    {
        return (int) $this->runs()->sum('tokens_in') + (int) $this->runs()->sum('tokens_out');
    }

    /** Folder for this run's handoff artifacts, relative to .aiw/. */
    public function runDir(): string
    {
        return 'runs/'.$this->id;
    }
}
