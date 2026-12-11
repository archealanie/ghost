<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AgentResource;
use App\Models\Agent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MetaController extends Controller
{
    public function agents(): AnonymousResourceCollection
    {
        return AgentResource::collection(Agent::orderBy('sort')->get());
    }

    public function engines(): JsonResponse
    {
        $engines = collect(config('ghost.catalog'))->map(fn (array $e, string $key) => [
            'key' => $key,
            'label' => $e['label'],
            'auth' => $e['auth'],
            'available' => $e['available'],
            'configured' => $e['configured'] ?? null,
        ])->values();

        return response()->json(['data' => $engines]);
    }
}
