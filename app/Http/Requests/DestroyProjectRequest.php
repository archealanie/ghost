<?php

namespace App\Http\Requests;

use App\Enums\RequestStatus;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Removing a project is refused while one of its runs is in progress or queued: stop it first. */
class DestroyProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            /** @var Project $project */
            $project = $this->route('project');
            $busy = $project->workRequests()
                ->whereIn('status', [...RequestStatus::activeValues(), RequestStatus::Waiting->value])
                ->pluck('id');
            if ($busy->isNotEmpty()) {
                $validator->errors()->add('project', 'This project has a run in progress or queued (#'.$busy->implode(', #').'). Stop it first, then remove the project.');
            }
        }];
    }
}
