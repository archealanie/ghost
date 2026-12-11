<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAgentRequest;
use App\Http\Resources\AgentResource;
use App\Models\Agent;

class AgentController extends Controller
{
    public function update(UpdateAgentRequest $request, Agent $agent): AgentResource
    {
        $agent->update($request->validated());

        return new AgentResource($agent);
    }
}
