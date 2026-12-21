<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Ghost-wide settings from the Settings page. Null for a setting brings its config/.env default back. */
class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $engines = array_keys(config('ghost.engines', []));

        return [
            'fallback_order' => ['sometimes', 'nullable', 'array', 'min:1'],
            'fallback_order.*' => ['distinct', Rule::in($engines)],
            'gates' => ['sometimes', 'nullable', 'array:'.implode(',', array_keys(config('ghost.gates')))],
            'gates.*' => ['boolean'],
            'default_budget_tokens' => ['sometimes', 'nullable', 'integer', 'min:10000', 'max:50000000'],
            'budget_per_story' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'max_stories' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            // Seconds: one agent step may run this long before Ghost stops it.
            'agent_timeout' => ['sometimes', 'nullable', 'integer', 'min:60', 'max:21600'],
            'stop_grace_seconds' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:60'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            // For the suggested commit command. Git keeps < > and line breaks out of a name.
            'commit_name' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[^<>\x00-\x1F]+$/'],
            'commit_email' => ['sometimes', 'nullable', 'string', 'max:190', 'email'],
        ];
    }
}
