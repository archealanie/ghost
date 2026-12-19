<?php

namespace App\Services;

use App\Engines\EngineManager;
use App\Engines\EngineResult;
use App\Engines\EngineTask;
use App\Engines\RouteDecision;
use App\Engines\Router;
use App\Enums\RunStatus;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** Runs one agent on one workflow step, streaming its activity to the DB and dashboard. */
class AgentRunner
{
    /** Facts about the agent's own machine, so it does not fail checks that cannot run there. */
    public const WHERE_YOU_RUN = "Where you run: inside Ghost's worker container, with no Docker and no browser. `localhost` is this container, not the user's machine. "
        ."The user's running app is reachable only at the address in the Project environment section, when there is one. Do not try to start Docker. "
        .'A check that cannot run here is not a failure: say it was not checked, why, and what the user can do.';

    public function __construct(
        private EngineManager $engines,
        private Router $router,
        private ProjectMemory $memory,
        private Broadcaster $broadcaster,
        private GitService $git,
        private ReviewFindings $findings,
        private ProjectEnvironment $environment,
    ) {}

    /**
     * @param  array  $step  workflow step definition
     * @param  array  $story  current story (per-story steps)
     */
    public function run(WorkRequest $request, Agent $agent, array $step, string $prompt, array $story = [], int $attempt = 0, ?string $resume = null): AgentRun
    {
        $tried = [];

        while (true) {
            $route = $this->router->resolve($request, $step, $agent, $story, $tried, $attempt);
            [$run, $rateLimited] = $this->runOnce($request, $agent, $step, $prompt, $story, $route, $resume);

            // Rate-limited: try the next engine in the fallback order once per engine.
            if ($rateLimited) {
                $tried[] = $route->engine;
                $resume = null;
                try {
                    $this->router->resolve($request, $step, $agent, $story, $tried, $attempt);
                } catch (Throwable) {
                    return $run;
                }

                continue;
            }

            return $run;
        }
    }

    private function runOnce(WorkRequest $request, Agent $agent, array $step, string $prompt, array $story, RouteDecision $route, ?string $resume): array
    {
        $rateLimited = false;
        $run = $request->runs()->create([
            'agent_id' => $agent->id,
            'step' => $step['id'],
            'story' => $story['n'] ?? null,
            'engine' => $route->engine,
            'model' => $route->model,
            'tier' => $route->tier,
            'status' => RunStatus::Running,
            'prompt' => $prompt,
            'started_at' => now(),
        ]);
        $run->setRelation('workRequest', $request);
        $run->setRelation('agent', $agent);
        $this->broadcaster->run($run);
        $this->event($run, 'status', ['text' => 'Routed to '.config("ghost.engines.{$route->engine}.label", $route->engine).($route->model ? " {$route->model}" : '').' ('.$route->reason.')', 'model' => $route->model]);

        // Stop pressed between dispatch and now: never start the CLI.
        if ($request->fresh()?->stateValue('stopped')) {
            $run->fill(['status' => RunStatus::Stopped, 'output' => 'Stopped by you before it started', 'finished_at' => now()])->save();
            $this->broadcaster->run($run);

            return [$run, false];
        }

        $system = trim($agent->instructions."\n\nProject memory lives in .aiw/. Your final message is saved as this step's handoff file, so make it the complete document.\n\n".self::WHERE_YOU_RUN);
        $path = $request->project->path;

        try {
            // One call at a time per provider (plan: throttle, never parallel on a subscription).
            $result = Cache::lock('ghost:engine:'.$route->engine, (int) config('ghost.agent_timeout', 1800) + 60)
                ->block((int) config('ghost.agent_timeout', 1800), fn () => $this->engines->engine($route->engine)->run(
                    new EngineTask($path, $prompt, $system, $step['mode'] ?? 'read', $route->model, $route->effort, $resume, $run->id, env: $this->environment->agentEnv($request->project),
                        images: array_map(fn ($p) => rtrim($path, '/')."/$p", array_values(array_unique([...array_filter($request->attachments ?? [], [Attachments::class, 'isImage']), ...$step['images'] ?? []])))),
                    function (string $type, array $payload) use ($run, $path) {
                        if ($type === 'diff' && ! empty($payload['files'])) {
                            // Worker runs git diff after file changes so the stream shows real lines.
                            $paths = array_column($payload['files'], 'path');
                            $payload['files'] = $this->git->fileDiffs($path, $paths) ?: $payload['files'];
                        }
                        $this->event($run, $type, $payload);
                    },
                ));

            $this->apply($run, $result);
            $rateLimited = $result->isRateLimited();
            if ($rateLimited) {
                // Later steps skip this engine until its reset time instead of failing on it again.
                $until = app(EngineManager::class)->markOutOfQuota($route->engine, (string) $result->error);
                $this->event($run, 'status', ['text' => "{$route->engine} is out of quota until ".$until->setTimezone(config('ghost.timezone', 'UTC'))->format('M j, g:i A').'. Trying the next engine.']);
            }
        } catch (Throwable $e) {
            report($e);
            $run->fill(['status' => RunStatus::Failed, 'output' => Str::limit($e->getMessage(), 2000)]);
            $this->event($run, 'error', ['text' => Str::limit($e->getMessage(), 500)]);
        }

        $run->finished_at = now();
        // Review rounds keep their verdict and first findings, so listing them never loads outputs.
        // Only a convenience: a summary that cannot be stored must never leave the run unfinished.
        try {
            $run->fill($this->findings->summarize($run));
            $run->save();
        } catch (Throwable $e) {
            report($e);
            $run->fill(['verdict' => null, 'findings' => null])->save();
        }
        $this->broadcaster->run($run);

        return [$run, $rateLimited];
    }

    private function apply(AgentRun $run, EngineResult $result): void
    {
        $run->fill([
            'status' => $result->stopped ? RunStatus::Stopped : ($result->successful ? RunStatus::Succeeded : RunStatus::Failed),
            'output' => $result->successful ? $result->output : ($result->error ?? $result->output),
            'exit_code' => $result->exitCode,
            'tokens_in' => $result->tokensIn,
            'tokens_cached' => $result->tokensCached,
            'tokens_out' => $result->tokensOut,
            'cost_usd' => $result->costUsd,
            'session_id' => $result->sessionId,
            'model' => $result->model ?? $run->model,
        ]);
        if (! $result->successful && ! $result->stopped) {
            $this->event($run, 'error', ['text' => Str::limit((string) $result->error, 500)]);
        }
    }

    private function event(AgentRun $run, string $type, array $payload): void
    {
        $event = $run->events()->create(['type' => $type, 'payload' => $payload]);
        $this->broadcaster->runEvent($run, $event);
    }
}
