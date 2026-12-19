<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAttachmentRequest;
use App\Models\Project;
use App\Services\Attachments;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Files attached to requests (paste, drop or attach in the request box): images and documents. */
class AttachmentController extends Controller
{
    public function store(StoreAttachmentRequest $request, Project $project, Attachments $attachments): JsonResponse
    {
        return response()->json(['data' => $attachments->store($project, $request->file('file') ?? $request->file('image'))], 201);
    }

    public function show(Project $project, string $name, Attachments $attachments): BinaryFileResponse
    {
        $file = $attachments->file($project, $name);
        abort_unless($file, 404);

        return response()->file($file, ['Cache-Control' => 'private, max-age=86400']);
    }
}
