<?php

namespace App\Http\Requests;

use App\Services\DocTemplates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDocTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->code)) {
            $this->merge(['code' => strtoupper(trim($this->code))]);
        }
    }

    public function rules(): array
    {
        $template = $this->route('template');
        $projectId = $this->has('project_id') ? $this->input('project_id') : $template?->project_id;

        return [
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/',
                Rule::unique('doc_templates', 'code')
                    ->where(fn ($q) => $projectId ? $q->where('project_id', $projectId) : $q->whereNull('project_id'))
                    ->ignore($template?->id),
            ],
            'kind' => ['sometimes', Rule::in(['document', 'design'])],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'use_for' => ['present', 'array'],
            'use_for.*' => ['string', Rule::in(array_keys($this->input('kind') === 'design' ? DocTemplates::DESIGN_TARGETS : DocTemplates::STEPS))],
            // A design template may be only screenshots; a document template needs its text.
            'body' => [$this->input('kind') === 'design' ? 'required_without:images' : 'required', 'nullable', 'string', 'min:20', 'max:100000'],
            'images' => ['sometimes', 'array', 'max:12'],
            'images.*' => ['string', 'regex:'.DocTemplates::IMAGE_NAME, function ($attribute, $name, $fail) {
                if (! app(DocTemplates::class)->imagePath($name)) {
                    $fail('An image was not uploaded. Add it again.');
                }
            }],
            'source' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => 'Use a short code of letters and numbers, like BRD or FSD.',
            'code.unique' => 'A template with this code already exists here.',
        ];
    }
}
