<?php

namespace App\Http\Requests;

use App\Services\ProjectEnvironment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckEnvironmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::connectionRules('connection', required: true);
    }

    /** Shared with DecideApprovalRequest (the environment gate sends the same fields). */
    public static function connectionRules(string $key, bool $required = false): array
    {
        $server = Rule::requiredIf(fn () => ! in_array(request()->input("$key.driver"), ProjectEnvironment::SERVERLESS, true) && request()->has($key));

        return [
            $key => [$required ? 'required' : 'nullable', 'array'],
            "$key.driver" => ["required_with:$key", Rule::in(ProjectEnvironment::DRIVERS)],
            "$key.host" => [$server, 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._:-]+$/'],
            "$key.port" => [$server, 'nullable', 'integer', 'between:1,65535'],
            "$key.database" => [$server, 'nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9_$-]+$/'],
            "$key.username" => ['nullable', 'string', 'max:128'],
            "$key.password" => ['nullable', 'string', 'max:255'],
            "$key.app_port" => ['nullable', 'integer', 'between:1,65535'],
        ];
    }
}
