<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePhasePresetRequest;
use App\Http\Requests\UpdatePhasePresetRequest;
use App\Models\PhasePreset;
use App\Services\PhasePresets;
use Illuminate\Http\JsonResponse;

/** Saved run options. Every response carries the full list, built-in ones first. */
class PhasePresetController extends Controller
{
    public function index(PhasePresets $presets): JsonResponse
    {
        return response()->json(['data' => $presets->list()]);
    }

    public function store(StorePhasePresetRequest $request, PhasePresets $presets): JsonResponse
    {
        $presets->create(trim($request->validated('label')), $request->validated('steps'), $request->validated('developers'));

        return response()->json(['data' => $presets->list()], 201);
    }

    public function update(UpdatePhasePresetRequest $request, PhasePreset $phasePreset, PhasePresets $presets): JsonResponse
    {
        $presets->update($phasePreset, $request->has('label') ? trim($request->validated('label')) : null, $request->validated('steps'), $request->validated('developers'));

        return response()->json(['data' => $presets->list()]);
    }

    public function destroy(PhasePreset $phasePreset, PhasePresets $presets): JsonResponse
    {
        $presets->delete($phasePreset);

        return response()->json(['data' => $presets->list()]);
    }
}
