<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Agent extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'name', 'role', 'phase', 'default_engine', 'tier', 'model', 'enabled', 'instructions', 'sort'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AgentRun::class);
    }

    public static function byKey(string $key): self
    {
        return static::where('key', $key)->firstOrFail();
    }
}
