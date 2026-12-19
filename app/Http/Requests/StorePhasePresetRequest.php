<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePhasePresetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:60'],
            // Step ids (any workflow); each workflow keeps only the ones it has.
            'steps' => ['required', 'array', 'min:1', 'max:30'],
            'steps.*' => ['string', 'distinct', 'regex:/^[a-z_]+$/'],
        ];
    }
}
