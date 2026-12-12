<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'default_engine' => ['sometimes', Rule::in(array_keys(config('ghost.engines')))],
            'tier' => ['sometimes', 'nullable', Rule::in(['deep', 'standard', 'fast'])],
            'enabled' => ['sometimes', 'boolean'],
            'instructions' => ['sometimes', 'string', 'max:10000'],
        ];
    }
}
