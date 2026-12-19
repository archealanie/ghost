<?php

namespace App\Http\Controllers\Api;

use App\Engines\EngineManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingsRequest;
use App\Http\Resources\AgentResource;
use App\Jobs\RunHealthCheck;
use App\Models\Agent;
use App\Services\EngineAuth;
use App\Services\GhostSettings;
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

    public function engines(EngineManager $engines, HealthCheck $health, EngineAuth $auth): JsonResponse
    {
        $checked = collect($health->last()['engines'] ?? [])->keyBy('key');
        $cli = $auth->keys();

        return response()->json(['data' => collect($engines->catalog())->map(fn ($e) => $e + [
            'health' => $checked[$e['key']] ?? null,
            // null: not a CLI sign-in engine, or not checked yet.
            'login' => in_array($e['key'], $cli, true) ? $auth->statusFor($e['key']) : null,
        ])->values()]);
    }

    public function workflows(): JsonResponse
    {
        return response()->json(['data' => collect(WorkflowDefinition::all())->map->toArray()->values()]);
    }

    /**
     * Settings screen. `values`/`defaults`: what you can change (and the config/.env value it falls
     * back to). `fixed`: what is set by the stack or by design and only shown. Secrets are never sent.
     */
    public function settings(EngineManager $engines, HealthCheck $health, GhostSettings $settings): JsonResponse
    {
        return response()->json(['data' => [
            'values' => $settings->values(),
            'defaults' => $settings->defaults(),
            'changed' => array_keys($settings->overrides()),
            'engines' => $engines->catalog(),
            'fixed' => [
                // Not a setting: Ghost only suggests git text, the user runs git.
                'git' => 'suggest_only',
                'projects_roots' => config('ghost.projects_roots'),
                'jail' => (bool) config('ghost.jail.enabled'),
            ],
            'health' => $health->last(),
        ]]);
    }

    public function updateSettings(UpdateSettingsRequest $request, GhostSettings $settings): JsonResponse
    {
        $settings->update($request->validated());

        return $this->settings(app(EngineManager::class), app(HealthCheck::class), $settings);
    }

    public function runHealth(): JsonResponse
    {
        RunHealthCheck::dispatch();

        return response()->json(['data' => ['queued' => true]], 202);
    }
}
