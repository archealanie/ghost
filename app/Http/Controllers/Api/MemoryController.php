<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Learning;
use App\Models\Project;
use App\Services\ProjectMemory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class MemoryController extends Controller
{
    public function index(Project $project, ProjectMemory $memory): JsonResponse
    {
        return response()->json(['data' => [
            'files' => $memory->files($project),
            'learnings' => $project->learnings()->with('workRequest:id,title')->latest('id')->limit(100)->get()->map(fn (Learning $l) => [
                'id' => $l->id,
                'text' => $l->text,
                'status' => $l->status,
                'request' => $l->workRequest?->title,
                'created_at' => $l->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    public function show(Request $request, Project $project, ProjectMemory $memory): JsonResponse
    {
        $path = (string) $request->validate(['path' => ['required', 'string', 'max:300']])['path'];

        try {
            return response()->json(['data' => ['path' => $path, 'content' => $memory->file($project, $path)]]);
        } catch (InvalidArgumentException) {
            abort(404, 'Not a memory file.');
        }
    }

    /** Edit a memory file from the dashboard (markdown or the routing policy only). */
    public function update(Request $request, Project $project, ProjectMemory $memory): JsonResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:300', 'regex:/^[\w\-\/. ]+\.(md|yaml)$/'],
            'content' => ['required', 'string', 'max:200000'],
        ]);

        try {
            $memory->put($project, $data['path'], $data['content']);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => ['path' => $data['path'], 'saved' => true]]);
    }

    /** Approve or reject a lesson the Tech Writer proposed; approved ones go into .aiw/learnings.md. */
    public function decideLearning(Request $request, Learning $learning, ProjectMemory $memory): JsonResponse
    {
        $data = $request->validate(['approved' => ['required', 'boolean'], 'text' => ['nullable', 'string', 'max:500']]);
        abort_unless($learning->status === 'pending', 409, 'Already decided.');

        $text = $data['text'] ?? $learning->text;
        $learning->update(['status' => $data['approved'] ? 'approved' : 'rejected', 'text' => $text]);
        if ($data['approved']) {
            $memory->appendLearning($learning->project, $text);
        }

        return response()->json(['data' => ['id' => $learning->id, 'status' => $learning->status]]);
    }
}
