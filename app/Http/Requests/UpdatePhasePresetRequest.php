<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePhasePresetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label' => ['required_without:steps', 'string', 'max:60'],
            // New steps for the option (any workflow's step ids, as when saving it).
            'steps' => ['required_without:label', 'array', 'min:1', 'max:30'],
            'steps.*' => ['string', 'distinct', 'regex:/^[a-z_]+$/'],
        ];
    }
}
