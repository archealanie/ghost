<?php

namespace App\Http\Requests;

use App\Services\DocTemplates;
use App\Services\PhasePresets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->ui_template) && $this->ui_template !== 'auto') {
            $this->merge(['ui_template' => strtoupper(trim($this->ui_template))]);
        }
    }

    public function rules(): array
    {
        return [
            // Default phase preset for new requests in this project (Settings). steps null = the preset's steps.
            'suggest_git' => ['sometimes', 'boolean'],
            // A UI design template's code, "auto" (the agents design it), or null (none).
            'ui_template' => ['sometimes', 'nullable', 'string', 'max:40', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== 'auto' && ! app(DocTemplates::class)->design($this->route('project'), $value)) {
                    $fail('There is no UI design template with that code.');
                }
            }],
            'default_phases' => ['sometimes', 'nullable', 'array'],
            'default_phases.preset' => ['required_with:default_phases', 'string', Rule::in([...app(PhasePresets::class)->keys(), 'custom'])],
            'default_phases.steps' => ['nullable', 'array'],
            'default_phases.steps.*' => ['string', 'regex:/^[a-z_]+$/'],
            // This project's own values for new requests (API only). A missing key means Ghost's default.
            'run_defaults' => ['sometimes', 'nullable', 'array'],
            'run_defaults.gates' => ['nullable', 'array:'.implode(',', array_keys(config('ghost.gates')))],
            'run_defaults.gates.*' => ['boolean'],
            'run_defaults.budget_tokens' => ['nullable', 'integer', 'min:10000', 'max:50000000'],
        ];
    }
}
