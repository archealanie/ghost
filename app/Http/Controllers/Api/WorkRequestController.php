<?php

namespace App\Http\Controllers\Api;

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreWorkRequestRequest;
use App\Http\Resources\WorkRequestResource;
use App\Models\Project;
use App\Models\WorkRequest;
use App\Services\Broadcaster;
use App\Workflows\AdjustmentWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class WorkRequestController extends Controller
{
    public function store(StoreWorkRequestRequest $request, Project $project, AdjustmentWorkflow $workflow, Broadcaster $broadcaster): JsonResponse
    {
        $body = $request->validated('body');

        $workRequest = $project->workRequests()->create([
            'type' => RequestType::Adjustment,
            'title' => $request->validated('title') ?: Str::limit(Str::squish($body), 80),
            'body' => $body,
            'engine_mode' => $request->validated('engine_mode') ?? 'auto',
            'status' => RequestStatus::Queued,
        ]);

        $broadcaster->request($workRequest);
        $workflow->start($workRequest);

        return (new WorkRequestResource($workRequest))->response()->setStatusCode(201);
    }

    public function show(WorkRequest $workRequest): WorkRequestResource
    {
        return new WorkRequestResource($workRequest->load(['runs.agent', 'approvals']));
    }
}
