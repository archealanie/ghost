<?php

namespace App\Http\Requests;

use App\Models\Agent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Give a skill to one agent, or take it away (from the Agents page). */
class AssignSkillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'agent' => ['required', 'string', Rule::in(Agent::query()->pluck('key')->all())],
            'assigned' => ['required', 'boolean'],
        ];
    }
}
