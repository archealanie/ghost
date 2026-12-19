<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DecideApprovalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'approved' => ['required', 'boolean'],
            'feedback' => ['nullable', 'string', 'max:10000'],
            // Environment gate only: the project's database connection and whether you will commit.
            ...CheckEnvironmentRequest::connectionRules('connection'),
            'commit' => ['nullable', 'boolean'],
            // Design question only: a UI template's code, or "auto" (the agents design it).
            'ui_template' => ['nullable', 'string', 'max:40'],
        ];
    }
}
