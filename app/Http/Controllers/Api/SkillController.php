<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignSkillRequest;
use App\Http\Requests\SaveSkillRequest;
use App\Http\Resources\SkillResource;
use App\Models\Project;
use App\Services\ProjectSkills;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * A project's skills (.aiw/skills/): edited on the Tuning page, assigned there or on the Agents page.
 * Also the shared skill library and the CLIs' own skills in the project.
 */
class SkillController extends Controller
{
    public function __construct(private ProjectSkills $skills) {}

    public function index(Project $project): AnonymousResourceCollection
    {
        return SkillResource::collection($this->skills->all($project));
    }

    public function store(SaveSkillRequest $request, Project $project): JsonResponse
    {
        return (new SkillResource($this->skills->save($project, $request->validated())))->response()->setStatusCode(201);
    }

    public function update(SaveSkillRequest $request, Project $project, string $skill): SkillResource
    {
        abort_unless($this->skills->find($project, $skill), 404);

        return new SkillResource($this->skills->save($project, $request->validated(), $skill));
    }

    public function assign(AssignSkillRequest $request, Project $project, string $skill): SkillResource
    {
        $saved = $this->skills->assign($project, $skill, $request->validated('agent'), $request->boolean('assigned'));
        abort_unless($saved, 404);

        return new SkillResource($saved);
    }

    public function destroy(Project $project, string $skill): Response
    {
        abort_unless($this->skills->delete($project, $skill), 404);

        return response()->noContent();
    }

    /** Copy the project skill into the shared library. */
    public function share(Project $project, string $skill): SkillResource
    {
        $saved = $this->skills->share($project, $skill);
        abort_unless($saved, 404);

        return new SkillResource($saved);
    }

    /** Copy a library skill into the project. */
    public function import(Project $project, string $skill): JsonResponse
    {
        $saved = $this->skills->import($project, $skill);
        abort_unless($saved, 404);

        return (new SkillResource($saved))->response()->setStatusCode(201);
    }

    /** Write the skill into the CLIs' own folders (.claude/skills/, .agents/skills/); answers with what they now hold. */
    public function export(Project $project, string $skill): JsonResponse
    {
        $found = $this->skills->exportToCli($project, $skill);
        abort_unless($found !== null, 404);

        return response()->json(['data' => $found]);
    }

    /** The CLIs' own skills found in the project: each CLI loads them itself when one fits. */
    public function cli(Project $project): JsonResponse
    {
        return response()->json(['data' => $this->skills->cliSkills($project)]);
    }

    public function library(): AnonymousResourceCollection
    {
        return SkillResource::collection($this->skills->library()->all());
    }

    public function forget(string $skill): Response
    {
        abort_unless($this->skills->library()->delete($skill), 404);

        return response()->noContent();
    }
}
