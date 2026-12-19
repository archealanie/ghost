<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAgentRequest;
use App\Http\Resources\AgentResource;
use App\Models\Agent;
use App\Services\AgentDefaults;

class AgentController extends Controller
{
    public function update(UpdateAgentRequest $request, Agent $agent): AgentResource
    {
        $agent->update($request->validated());

        return new AgentResource($agent);
    }

    /** Back to Ghost's built-in name, role and instructions. Engine, tier and model stay as you set them. */
    public function restoreDefaults(Agent $agent): AgentResource
    {
        $default = AgentDefaults::for($agent->key);
        abort_unless($default, 404, 'This agent has no built-in default.');
        $agent->update(['name' => $default['name'], 'role' => $default['role'], 'instructions' => $default['instructions']]);

        return new AgentResource($agent);
    }
}
