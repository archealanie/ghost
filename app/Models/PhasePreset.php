<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A run option you saved: a name, the steps it runs and who does the build steps (null = both developers). Its key is "saved_<id>". */
class PhasePreset extends Model
{
    protected $fillable = ['key', 'label', 'steps', 'developers'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'developers' => 'array'];
    }
}
