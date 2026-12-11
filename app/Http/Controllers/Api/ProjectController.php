<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\DashboardService;
use App\Services\ProjectOnboarder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProjectController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ProjectResource::collection(Project::orderBy('name')->get());
    }

    public function store(StoreProjectRequest $request, ProjectOnboarder $onboarder): JsonResponse
    {
        $project = $onboarder->onboard(
            $request->validated('path'),
            $request->validated('name'),
            $request->validated('default_engine') ?? 'claude',
        );

        return (new ProjectResource($project))->response()->setStatusCode(201);
    }

    public function dashboard(Project $project, DashboardService $dashboard): JsonResponse
    {
        return response()->json(['data' => $dashboard->forProject($project)]);
    }
}
