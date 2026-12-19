<?php

namespace App\Http\Requests;

use App\Services\Attachments;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // "image" is the older field name (images only); "file" takes any attachment.
        return [
            'image' => ['required_without:file', 'file', 'mimes:png,jpg,jpeg,webp,gif', 'max:10240'],
            'file' => ['required_without:image', 'file', 'max:20480', function ($attribute, UploadedFile $file, $fail) {
                $ext = strtolower($file->getClientOriginalExtension());
                if (! in_array($ext, Attachments::extensions(), true)) {
                    $fail('Attach an image (PNG, JPG, WebP, GIF) or a Markdown, text, JSON, PDF or Word (.docx) file.');

                    return;
                }
                // The content must match the name: no renamed binaries.
                $mime = (string) $file->getMimeType();
                $ok = match (true) {
                    in_array($ext, Attachments::IMAGES, true) => str_starts_with($mime, 'image/'),
                    $ext === 'pdf' => $mime === 'application/pdf',
                    $ext === 'docx' => in_array($mime, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'], true),
                    default => str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/x-empty', 'inode/x-empty'], true),
                };
                if (! $ok) {
                    $fail("This file does not look like a .$ext file.");
                }
            }],
        ];
    }

    public function messages(): array
    {
        return ['image.mimes' => 'Attach a PNG, JPG, WebP or GIF image.', 'image.max' => 'Images can be up to 10 MB.', 'file.max' => 'Files can be up to 20 MB.'];
    }
}
