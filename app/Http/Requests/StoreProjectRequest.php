<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:512'],
            'name' => ['nullable', 'string', 'max:120'],
            'default_engine' => ['nullable', 'string', Rule::in(array_keys(config('ghost.engines')))],
            'trust' => ['sometimes', 'boolean'],
            'git_init' => ['sometimes', 'boolean'],
            'index' => ['sometimes', 'boolean'],
        ];
    }
}
