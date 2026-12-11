<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AgentRunResource;
use App\Http\Resources\RunEventResource;
use App\Models\AgentRun;
use Illuminate\Http\JsonResponse;

class AgentRunController extends Controller
{
    /** Live activity screen: one agent run with its full event log (capped). */
    public function show(AgentRun $agentRun): JsonResponse
    {
        $agentRun->load('agent');
        $events = $agentRun->events()->orderBy('id')->limit(1000)->get()->each(fn ($e) => $e->setRelation('run', $agentRun));

        return response()->json(['data' => [
            'run' => new AgentRunResource($agentRun),
            'prompt' => $agentRun->prompt,
            'events' => RunEventResource::collection($events),
        ]]);
    }
}
