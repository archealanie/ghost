<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignSkillRequest;
use App\Http\Requests\SaveSkillRequest;
use App\Http\Resources\SkillResource;
use App\Services\AgentSkills;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/** The agents' skills, shared by every project: edited and assigned on the Agents page. */
class SkillController extends Controller
{
    public function __construct(private AgentSkills $skills) {}

    public function index(): AnonymousResourceCollection
    {
        return SkillResource::collection($this->skills->all());
    }

    public function store(SaveSkillRequest $request): JsonResponse
    {
        return (new SkillResource($this->skills->save($request->validated())))->response()->setStatusCode(201);
    }

    public function update(SaveSkillRequest $request, string $skill): SkillResource
    {
        abort_unless($this->skills->find($skill), 404);

        return new SkillResource($this->skills->save($request->validated(), $skill));
    }

    public function assign(AssignSkillRequest $request, string $skill): SkillResource
    {
        $saved = $this->skills->assign($skill, $request->validated('agent'), $request->boolean('assigned'));
        abort_unless($saved, 404);

        return new SkillResource($saved);
    }

    public function destroy(string $skill): Response
    {
        abort_unless($this->skills->delete($skill), 404);

        return response()->noContent();
    }
}
