<?php

namespace App\Http\Requests;

use App\Enums\RequestType;
use App\Models\Agent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST, name required) or update (PUT, every field optional) a project skill. */
class SaveSkillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'body' => ['sometimes', 'nullable', 'string', 'max:60000'],
            'enabled' => ['sometimes', 'boolean'],
            'agents' => ['sometimes', 'array'],
            'agents.*' => ['string', Rule::in(Agent::query()->pluck('key')->all())],
            // Only when the request mentions one of these words (none: always).
            'keywords' => ['sometimes', 'array', 'max:30'],
            'keywords.*' => ['string', 'min:2', 'max:60'],
            // Only for these request types (none: every type).
            'types' => ['sometimes', 'array'],
            'types.*' => ['string', Rule::in(array_map(fn (RequestType $t) => $t->value, RequestType::cases()))],
        ];
    }
}
