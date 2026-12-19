<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitLoginCodeRequest;
use App\Services\EngineAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Engines screen: CLI sign-in state and sign-in flows. */
class EngineController extends Controller
{
    public function auth(EngineAuth $auth): JsonResponse
    {
        return response()->json(['data' => $auth->overview()]);
    }

    public function refresh(EngineAuth $auth): JsonResponse
    {
        $auth->requestRefresh();

        return response()->json(['data' => $auth->overview()], 202);
    }

    public function login(string $engine, Request $request, EngineAuth $auth): JsonResponse
    {
        $replace = (bool) ($request->validate(['replace' => ['sometimes', 'boolean']])['replace'] ?? false);

        return response()->json(['data' => $auth->start($engine, $replace)], 202);
    }

    public function code(string $engine, SubmitLoginCodeRequest $request, EngineAuth $auth): JsonResponse
    {
        return response()->json(['data' => $auth->submitCode($engine, $request->validated('code'))]);
    }

    public function cancel(string $engine, EngineAuth $auth): JsonResponse
    {
        $auth->cancel($engine);

        return response()->json(['data' => $auth->session($engine)]);
    }

    public function logout(string $engine, EngineAuth $auth): JsonResponse
    {
        $auth->requestLogout($engine);

        return response()->json(['data' => ['queued' => true]], 202);
    }
}
