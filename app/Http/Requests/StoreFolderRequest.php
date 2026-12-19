<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreFolderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'parent' => ['required', 'string', 'max:512'],
            // One plain folder name: letters, digits, dot, dash, underscore; no leading dot, no slashes.
            'name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_][A-Za-z0-9._-]*$/'],
        ];
    }

    public function messages(): array
    {
        return ['name.regex' => 'Use letters, numbers, dots, dashes or underscores, and do not start with a dot.'];
    }
}
