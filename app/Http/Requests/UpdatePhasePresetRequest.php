<?php

namespace App\Http\Requests;

use App\Services\StoryPlanner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            // Who does the build steps. Missing or null = both, picked per story.
            'developers' => ['nullable', 'array', 'min:1'],
            'developers.*' => ['string', 'distinct', Rule::in(StoryPlanner::DEVELOPERS)],
        ];
    }
}
