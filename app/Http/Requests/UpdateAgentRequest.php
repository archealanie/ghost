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
            // An exact model id for the pinned engine; null lets the tier pick the model.
            'model' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/\[\]-]*$/'],
            'enabled' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'string', 'min:2', 'max:60'],
            'role' => ['sometimes', 'nullable', 'string', 'max:120'],
            'instructions' => ['sometimes', 'string', 'min:10', 'max:20000'],
        ];
    }
}
