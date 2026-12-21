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
        'status', 'pause_requested', 'pending_step', 'pending_feedback', 'current_step', 'start_branch', 'start_head', 'diff_base', 'phases', 'suggest_git', 'summary', 'state', 'attachments',
    ];

    protected function casts(): array
    {
        return [
            'type' => RequestType::class,
            'status' => RequestStatus::class,
            'gates' => 'array',
            'overrides' => 'array',
            'state' => 'array',
            'phases' => 'array',
            'suggest_git' => 'boolean',
            'attachments' => 'array',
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

    /** Null phases = every step of the workflow. */
    public function runsPhase(string $stepId): bool
    {
        if ($this->phases === null || in_array($stepId, $this->phases, true)) {
            return true;
        }

        return self::scaffoldsAnyway($this->type, $stepId, $this->phases);
    }

    /** A new project's Docker stack is DevOps' work: scaffold runs whenever the project gets built, picked or not. */
    public static function scaffoldsAnyway(?RequestType $type, string $stepId, array $phases): bool
    {
        return $stepId === 'scaffold' && $type === RequestType::NewProject && in_array('implement', $phases, true);
    }

    /** Ref the reviewer and the handoff card diff against: what you typed, else HEAD when the run started. */
    public function diffBase(): ?string
    {
        return $this->diff_base ?: $this->start_head;
    }

    /**
     * Tokens counted against the budget. Cached re-reads (the agent CLI re-reading its own
     * conversation every turn) cost about a tenth of a fresh token, so they count at that weight.
     */
    public function tokensUsed(): int
    {
        $runs = $this->runs()->selectRaw('COALESCE(SUM(tokens_in),0) AS tin, COALESCE(SUM(tokens_cached),0) AS cached, COALESCE(SUM(tokens_out),0) AS tout')->toBase()->first();
        $weight = (float) config('ghost.cached_token_weight', 0.1);

        return (int) round($runs->tin - $runs->cached + $runs->cached * $weight + $runs->tout);
    }

    /** Folder for this run's handoff artifacts, relative to .aiw/. */
    public function runDir(): string
    {
        return 'runs/'.$this->id;
    }
}
