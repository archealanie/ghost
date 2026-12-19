<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImportDocTemplateRequest;
use App\Http\Requests\SaveDocTemplateRequest;
use App\Http\Requests\StoreAttachmentRequest;
use App\Http\Resources\DocTemplateResource;
use App\Models\DocTemplate;
use App\Services\DocTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Document templates (BRD, FSD, DFS...) and UI design templates: shared by every project, or one project's own. */
class DocTemplateController extends Controller
{
    /** Shared templates plus the given project's own. */
    public function index(Request $request): JsonResponse
    {
        $projectId = $request->integer('project_id') ?: null;
        $templates = DocTemplate::query()
            ->where(fn ($q) => $q->whereNull('project_id')->when($projectId, fn ($q) => $q->orWhere('project_id', $projectId)))
            ->orderBy('code')->get();

        return response()->json([
            'data' => DocTemplateResource::collection($templates)->resolve(),
            'steps' => DocTemplates::STEPS,
            'design_targets' => DocTemplates::DESIGN_TARGETS,
        ]);
    }

    public function store(SaveDocTemplateRequest $request): DocTemplateResource
    {
        return new DocTemplateResource(DocTemplate::create(['body' => '', ...array_filter($request->validated(), fn ($v) => $v !== null)]));
    }

    public function update(SaveDocTemplateRequest $request, DocTemplate $template, DocTemplates $templates): DocTemplateResource
    {
        $old = $template->images ?? [];
        $template->update([...$request->validated(), 'body' => $request->validated('body') ?? '']);
        $templates->deleteImages(array_diff($old, $template->images ?? []));

        return new DocTemplateResource($template);
    }

    public function destroy(DocTemplate $template, DocTemplates $templates): Response
    {
        $templates->deleteImages($template->images ?? []);
        $template->delete();

        return response()->noContent();
    }

    /** One reference image for a UI design template; the template keeps its name when you save. */
    public function storeImage(StoreAttachmentRequest $request, DocTemplates $templates): JsonResponse
    {
        return response()->json(['data' => ['name' => $templates->storeImage($request->file('image'))]], 201);
    }

    public function image(string $name, DocTemplates $templates): BinaryFileResponse
    {
        $file = $templates->imagePath($name);
        abort_unless($file, 404);

        return response()->file($file, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** Reads an uploaded .md, .txt or .docx into text for the editor; nothing is saved yet. */
    public function import(ImportDocTemplateRequest $request, DocTemplates $templates): JsonResponse
    {
        try {
            return response()->json(['data' => $templates->import($request->file('file'))]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
    }
}
