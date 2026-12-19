<?php

namespace App\Http\Requests;

use App\Services\ReviewFindings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListReviewFindingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'filter' => ['nullable', Rule::in(ReviewFindings::FILTERS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
