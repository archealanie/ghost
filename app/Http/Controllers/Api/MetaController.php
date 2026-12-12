<?php

namespace App\Http\Controllers\Api;

use App\Engines\EngineManager;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgentResource;
use App\Jobs\RunHealthCheck;
use App\Models\Agent;
use App\Services\HealthCheck;
use App\Workflows\WorkflowDefinition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MetaController extends Controller
{
    public function agents(): AnonymousResourceCollection
    {
        $agents = Agent::query()
            ->withCount('runs')
            ->withSum('runs as tokens_in_sum', 'tokens_in')
            ->withSum('runs as tokens_out_sum', 'tokens_out')
            ->withMax('runs as last_run_at', 'started_at')
            ->orderBy('sort')
            ->get()
            ->each(fn ($a) => $a->tokens_sum = (int) $a->tokens_in_sum + (int) $a->tokens_out_sum);

        return AgentResource::collection($agents);
    }

    public function engines(EngineManager $engines, HealthCheck $health): JsonResponse
    {
        $checked = collect($health->last()['engines'] ?? [])->keyBy('key');

        return response()->json(['data' => collect($engines->catalog())->map(fn ($e) => $e + [
            'health' => $checked[$e['key']] ?? null,
        ])->values()]);
    }

    public function workflows(): JsonResponse
    {
        return response()->json(['data' => collect(WorkflowDefinition::all())->map->toArray()->values()]);
    }

    /** Settings screen: everything is read from config/.env; secrets are never sent. */
    public function settings(EngineManager $engines, HealthCheck $health): JsonResponse
    {
        return response()->json(['data' => [
            'engines' => $engines->catalog(),
            'fallback_order' => config('ghost.fallback_order'),
            'agent_tiers' => config('ghost.agent_tiers'),
            'gates' => config('ghost.gates'),
            'default_budget_tokens' => config('ghost.default_budget_tokens'),
            'max_fix_rounds' => config('ghost.max_fix_rounds'),
            'agent_timeout' => config('ghost.agent_timeout'),
            'projects_roots' => config('ghost.projects_roots'),
            'health' => $health->last(),
        ]]);
    }

    public function runHealth(): JsonResponse
    {
        RunHealthCheck::dispatch();

        return response()->json(['data' => ['queued' => true]], 202);
    }
}
