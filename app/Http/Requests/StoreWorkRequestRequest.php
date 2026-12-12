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
        $engines = array_keys(config('ghost.engines'));

        return [
            'body' => ['required', 'string', 'min:5', 'max:20000'],
            'title' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', Rule::in(['auto', 'new_project', 'feature', 'adjustment', 'bugfix'])],
            'engine_mode' => ['nullable', Rule::in(['auto', ...$engines])],
            'gates' => ['nullable', 'array'],
            'gates.*' => ['boolean'],
            'budget_tokens' => ['nullable', 'integer', 'min:10000', 'max:50000000'],
            'agents' => ['nullable', 'array'],
            'agents.*.engine' => ['nullable', Rule::in($engines)],
            'agents.*.tier' => ['nullable', Rule::in(['deep', 'standard', 'fast'])],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $busy = $this->route('project')->workRequests()
                ->whereIn('status', RequestStatus::activeValues())
                ->exists();

            if ($busy) {
                $validator->errors()->add('body', 'Ghost is already working on a request in this project. Finish, stop or reject it first.');
            }

            foreach (array_keys($this->input('gates', [])) as $gate) {
                if (! in_array($gate, ['plan', 'architecture', 'review', 'merge'], true)) {
                    $validator->errors()->add('gates', "Unknown gate [$gate].");
                }
            }
        }];
    }
}
