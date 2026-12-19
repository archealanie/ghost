<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportDocTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:10240', function ($attribute, $file, $fail) {
                if (! in_array(strtolower($file->getClientOriginalExtension()), ['md', 'markdown', 'txt', 'docx'], true)) {
                    $fail('Upload a Markdown (.md), text (.txt) or Word (.docx) file.');
                }
            }],
        ];
    }
}
