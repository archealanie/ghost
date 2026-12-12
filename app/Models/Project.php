<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Project extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'path', 'kind', 'default_engine', 'stack', 'onboarded_at', 'trusted_at'];

    protected function casts(): array
    {
        return [
            'stack' => 'array',
            'onboarded_at' => 'datetime',
            'trusted_at' => 'datetime',
        ];
    }

    public function workRequests(): HasMany
    {
        return $this->hasMany(WorkRequest::class);
    }

    public function learnings(): HasMany
    {
        return $this->hasMany(Learning::class);
    }

    public function latestRequest(): HasOne
    {
        return $this->hasOne(WorkRequest::class)->latestOfMany();
    }

    public function memoryPath(string $file = ''): string
    {
        return rtrim($this->path, '/').'/.aiw'.($file !== '' ? '/'.ltrim($file, '/') : '');
    }
}
