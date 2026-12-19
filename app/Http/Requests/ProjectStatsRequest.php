<?php

namespace App\Http\Requests;

use App\Services\ProjectStats;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProjectStatsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'days' => ['nullable', 'integer', Rule::in(ProjectStats::RANGES)],
            'request' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** Whose tickets to show; null means the running request, else the latest with stories. */
    public function requestId(): ?int
    {
        return $this->filled('request') ? (int) $this->input('request') : null;
    }

    /** Null means all time. */
    public function days(): ?int
    {
        return $this->filled('days') ? (int) $this->input('days') : null;
    }
}
