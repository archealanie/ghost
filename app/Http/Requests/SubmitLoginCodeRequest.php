<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitLoginCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:512', 'regex:/^\S+$/']];
    }

    public function messages(): array
    {
        return ['code.regex' => 'Paste the code exactly as shown, without spaces.'];
    }
}
