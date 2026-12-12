<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ControlRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route('action')) {
            'message' => ['text' => ['required', 'string', 'max:5000']],
            'switch' => [
                'engine' => ['nullable', Rule::in(['auto', ...array_keys(config('ghost.engines'))])],
                'restart' => ['nullable', 'boolean'],
            ],
            default => [],
        };
    }
}
