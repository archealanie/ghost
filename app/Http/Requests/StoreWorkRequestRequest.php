<?php

namespace App\Http\Requests;

use App\Enums\RequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWorkRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:5', 'max:20000'],
            'title' => ['nullable', 'string', 'max:160'],
            // MVP ships the adjustment workflow; feature/new project come next.
            'type' => ['nullable', Rule::in(['adjustment'])],
            'engine_mode' => ['nullable', Rule::in(['auto', ...array_keys(config('ghost.engines'))])],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $project = $this->route('project');
            $busy = $project->workRequests()
                ->whereIn('status', [RequestStatus::Queued, RequestStatus::Running, RequestStatus::NeedsApproval])
                ->exists();

            if ($busy) {
                $validator->errors()->add('body', 'Ghost is already working on a request in this project. Finish or reject it first.');
            }
        }];
    }
}
