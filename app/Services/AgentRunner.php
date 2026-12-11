<?php

namespace App\Services;

use App\Engines\EngineManager;
use App\Engines\EngineTask;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\WorkRequest;
use Illuminate\Support\Str;
use Throwable;

/** Runs one agent on one workflow step, streaming its activity to the DB and dashboard. */
class AgentRunner
{
    public function __construct(
        private EngineManager $engines,
        private ProjectMemory $memory,
        private Broadcaster $broadcaster,
    ) {}

    public function run(WorkRequest $request, Agent $agent, string $step, string $prompt, bool $readOnly = false): AgentRun
    {
        $engineKey = $this->engines->forStep($step, $request->engine_mode, $agent->default_engine);

        $run = $request->runs()->create([
            'agent_id' => $agent->id,
            'step' => $step,
            'engine' => $engineKey,
            'status' => RunStatus::Running,
            'prompt' => $prompt,
            'started_at' => now(),
        ]);
        $run->setRelation('workRequest', $request);
        $run->setRelation('agent', $agent);
        $this->broadcaster->run($run);

        $system = trim($agent->instructions."\n\nProject memory (from .aiw/):\n".$this->memory->contextFor($request->project));

        try {
            $result = $this->engines->engine($engineKey)->run(
                new EngineTask($request->project->path, $prompt, $system, $readOnly),
                function (string $type, array $payload) use ($run) {
                    $event = $run->events()->create(['type' => $type, 'payload' => $payload]);
                    $this->broadcaster->runEvent($run, $event);
                },
            );

            $run->fill([
                'status' => $result->successful ? RunStatus::Succeeded : RunStatus::Failed,
                'output' => $result->successful ? $result->output : ($result->error ?? $result->output),
                'exit_code' => $result->exitCode,
                'tokens_in' => $result->tokensIn,
                'tokens_out' => $result->tokensOut,
            ]);
        } catch (Throwable $e) {
            report($e);
            $run->fill(['status' => RunStatus::Failed, 'output' => Str::limit($e->getMessage(), 2000)]);
        }

        $run->finished_at = now();
        $run->save();
        $this->broadcaster->run($run);

        return $run;
    }
}
