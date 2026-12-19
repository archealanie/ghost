<?php

namespace App\Http\Requests;

use App\Enums\RequestStatus;
use App\Services\Attachments;
use App\Services\GitService;
use App\Services\PhasePresets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreWorkRequestRequest extends FormRequest
{
    /** "stop please", "cancel", "abort now"… typed while a run is active: that is a Stop, never a new request. */
    public const STOP_PATTERN = '/^\s*(stop|cancel|abort|halt|kill)\b/i';

    public function authorize(): bool
    {
        return true;
    }

    /** Safety net before validation: a stop-like message while busy gets 409 {"hint":"stop"}, not a run. */
    protected function prepareForValidation(): void
    {
        if ($this->projectBusy() && preg_match(self::STOP_PATTERN, (string) $this->input('body'))) {
            throw new HttpResponseException(response()->json([
                'message' => 'A run is active in this project. Use Stop to end it; this message did not start a new request.',
                'hint' => 'stop',
            ], 409));
        }
    }

    public function rules(): array
    {
        $engines = array_keys(config('ghost.engines'));

        return [
            'body' => ['required', 'string', 'min:5', 'max:20000'],
            'title' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', Rule::in(['auto', 'new_project', 'feature', 'adjustment', 'bugfix', 'question'])],
            'engine_mode' => ['nullable', Rule::in(['auto', ...$engines])],
            'gates' => ['nullable', 'array'],
            'gates.*' => ['boolean'],
            'budget_tokens' => ['nullable', 'integer', 'min:10000', 'max:50000000'],
            'agents' => ['nullable', 'array'],
            'agents.*.engine' => ['nullable', Rule::in($engines)],
            'agents.*.tier' => ['nullable', Rule::in(['deep', 'standard', 'fast'])],
            // Step ids of the chosen workflow; checked against it once the type is known. Null = full cycle.
            'phases' => ['nullable', 'array', 'min:1'],
            'phases.*' => ['string', 'distinct', 'regex:/^[a-z_]+$/'],
            'phase_preset' => ['nullable', 'string', Rule::in([...app(PhasePresets::class)->keys(), 'custom'])],
            'diff_base' => ['nullable', 'string', 'max:200'],
            'suggest_git' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['string', 'max:200'],
            // Explicit "Queue as new request" while another one runs. Typing alone never starts a run.
            'queue' => ['nullable', 'boolean'],
            // "new": you chose to send this text as a new request even though it reads like "continue".
            'intent' => ['nullable', Rule::in(['new'])],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->projectBusy() && ! $this->boolean('queue')) {
                $validator->errors()->add('body', 'Ghost is already working on a request in this project. Message the running agent, stop it, or queue this as a new request.');
            }

            $images = (array) ($this->input('attachments') ?? []);
            if ($images && count(app(Attachments::class)->valid($this->route('project'), $images)) !== count($images)) {
                $validator->errors()->add('attachments', 'One of the attached files is missing. Attach it again.');
            }

            foreach (array_keys($this->input('gates', []) ?? []) as $gate) {
                if (! array_key_exists($gate, config('ghost.gates'))) {
                    $validator->errors()->add('gates', "Unknown gate [$gate].");
                }
            }

            $base = $this->input('diff_base');
            if (filled($base) && ! app(GitService::class)->verify($this->route('project')->path, (string) $base)) {
                $validator->errors()->add('diff_base', "[$base] is not a commit, branch or tag in this repository.");
            }
        }];
    }

    private function projectBusy(): bool
    {
        return $this->route('project')->workRequests()
            ->whereIn('status', RequestStatus::activeValues())
            ->exists();
    }
}
