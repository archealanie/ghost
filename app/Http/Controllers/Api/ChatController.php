<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChatRequest;
use App\Http\Resources\WorkRequestResource;
use App\Models\Project;
use App\Services\GhostChat;
use Illuminate\Http\JsonResponse;

class ChatController extends Controller
{
    /** One message in the request box: Ghost answers, and acts when it is sure what you mean. */
    public function store(ChatRequest $request, Project $project, GhostChat $chat): JsonResponse
    {
        $answer = $chat->handle($project, trim($request->validated('text')));
        if (isset($answer['request'])) {
            $answer['request'] = new WorkRequestResource($answer['request']->fresh()->load(['runs.agent', 'approvals']));
        }

        return response()->json(['data' => $answer]);
    }
}
