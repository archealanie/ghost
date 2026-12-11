<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'path', 'default_engine', 'stack', 'onboarded_at'];

    protected function casts(): array
    {
        return [
            'stack' => 'array',
            'onboarded_at' => 'datetime',
        ];
    }

    public function workRequests(): HasMany
    {
        return $this->hasMany(WorkRequest::class);
    }

    public function memoryPath(string $file = ''): string
    {
        return rtrim($this->path, '/').'/.aiw'.($file !== '' ? '/'.ltrim($file, '/') : '');
    }
}
