<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A run option you saved: a name and the steps it runs. Its key is "saved_<id>". */
class PhasePreset extends Model
{
    protected $fillable = ['key', 'label', 'steps'];

    protected function casts(): array
    {
        return ['steps' => 'array'];
    }
}
