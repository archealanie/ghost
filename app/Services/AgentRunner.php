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

    /** For agents that run Docker (config ghost.agent_docker), instead of WHERE_YOU_RUN. */
    public const WHERE_YOU_RUN_DOCKER = "Where you run: inside Ghost's worker container, with no browser. You can run Docker: `docker` and `docker compose` "
        .'reach the Docker of the user\'s machine. Project folders are mounted at the same path there, so bind mounts in the compose file work. '
        .'Containers you start publish their ports on the user\'s machine: from here, reach them at host.docker.internal, not localhost (that is this container). '
        .'Work only with this project\'s containers, images and volumes (its compose project). Never touch Ghost\'s own containers or other projects\', '
        .'never delete volumes or prune, and do not run privileged containers or mount folders outside the project. '
        .'A check that cannot run here is not a failure: say it was not checked, why, and what the user can do.';

    /** Saves output tokens. The handoff file must stay whole: later steps and the verdict checks read it. */
    public const NO_NARRATION = 'Work without narration: write no messages between tool calls. '
        .'This does not apply to your final message: keep it complete, with every section, heading and detail the task asks for.';

    /** Added to the prompt when a fix round continues the developer's earlier session. */
    public const CONTINUED = '_You are continuing your own earlier session on this work. Use what you already know instead of exploring again, '
        .'but files may have changed since: read a file again before you edit it._';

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
     * @param  ?AgentRun  $previous  the round this one fixes: its session is continued when that saves tokens
     */
    public function run(WorkRequest $request, Agent $agent, array $step, string $prompt, array $story = [], int $attempt = 0, ?AgentRun $previous = null): AgentRun
    {
        $tried = [];

        while (true) {
            $route = $this->router->resolve($request, $step, $agent, $story, $tried, $attempt);
            [$run, $rateLimited] = $this->runOnce($request, $agent, $step, $prompt, $story, $route, $previous);

            // Rate-limited: try the next engine in the fallback order once per engine.
            if ($rateLimited) {
                $tried[] = $route->engine;
                $previous = null;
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

    private function runOnce(WorkRequest $request, Agent $agent, array $step, string $prompt, array $story, RouteDecision $route, ?AgentRun $previous): array
    {
        $rateLimited = false;
        $resume = $this->resumableSession($previous, $agent, $route);
        $run = $request->runs()->create([
            'agent_id' => $agent->id,
            'step' => $step['id'],
            'story' => $story['n'] ?? null,
            'engine' => $route->engine,
            'model' => $route->model,
            'tier' => $route->tier,
            'status' => RunStatus::Running,
            'prompt' => $resume ? $prompt."\n\n".self::CONTINUED : $prompt,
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

        $docker = self::dockerEnv($agent, $step['mode'] ?? 'read');
        $system = trim($agent->instructions."\n\nProject memory lives in .aiw/. Your final message is saved as this step's handoff file, so make it the complete document.\n\n".self::NO_NARRATION."\n\n".($docker ? self::WHERE_YOU_RUN_DOCKER : self::WHERE_YOU_RUN));
        $path = $request->project->path;

        try {
            $call = fn (?string $session) => $this->engines->engine($route->engine)->run(
                new EngineTask($path, $run->prompt, $system, $step['mode'] ?? 'read', $route->model, $route->effort, $session, $run->id, env: [...$this->environment->agentEnv($request->project), ...$docker],
                    images: array_map(fn ($p) => rtrim($path, '/')."/$p", array_values(array_unique([...array_filter($request->attachments ?? [], [Attachments::class, 'isImage']), ...$step['images'] ?? []])))),
                function (string $type, array $payload) use ($run, $path) {
                    if ($type === 'diff' && ! empty($payload['files'])) {
                        // Worker runs git diff after file changes so the stream shows real lines.
                        $paths = array_column($payload['files'], 'path');
                        $payload['files'] = $this->git->fileDiffs($path, $paths) ?: $payload['files'];
                    }
                    $this->event($run, $type, $payload);
                },
            );
            // One call at a time per provider (plan: throttle, never parallel on a subscription).
            $result = Cache::lock('ghost:engine:'.$route->engine, (int) config('ghost.agent_timeout', 1800) + 60)
                ->block((int) config('ghost.agent_timeout', 1800), function () use ($call, $resume, $run, $prompt) {
                    if ($resume) {
                        $this->event($run, 'status', ['text' => 'Continuing the earlier session']);
                    }
                    $result = $call($resume);
                    // The session is gone (the CLI cleaned it up): nothing ran, so start a new one.
                    if ($resume && ! $result->successful && ! $result->stopped && $result->tokensIn === 0 && ! $result->isRateLimited()) {
                        $this->event($run, 'status', ['text' => 'The earlier session could not be continued. Starting a new one.']);
                        $run->forceFill(['prompt' => $prompt])->save();
                        $result = $call(null);
                    }

                    return $result;
                });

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

    /**
     * DOCKER_HOST for agents that may run Docker, on steps that may change things; [] for everyone else.
     * GHOST_AGENT_DOCKER lets ghost-bash-guard allow docker for them (and only them).
     *
     * @return array<string, string>
     */
    public static function dockerEnv(Agent $agent, string $mode): array
    {
        $socket = (string) config('ghost.agent_docker.socket');

        return config('ghost.agent_docker.enabled') && $mode !== 'read' && in_array($agent->key, (array) config('ghost.agent_docker.agents'), true)
            && $socket !== '' && file_exists($socket)
            ? ['DOCKER_HOST' => "unix://$socket", 'GHOST_AGENT_DOCKER' => '1']
            : [];
    }

    /**
     * The previous round's session when continuing it is cheaper than a cold start (config ghost.resume), else null.
     * Claude only: `codex exec resume` takes other arguments and its usage numbers are unchecked.
     */
    private function resumableSession(?AgentRun $previous, Agent $agent, RouteDecision $route): ?string
    {
        if (! $previous?->session_id || ! config('ghost.resume.enabled') || $route->engine !== 'claude'
            || $previous->status !== RunStatus::Succeeded || $previous->engine !== $route->engine || $previous->agent_id !== $agent->id
            // The run stores the full model id, the route may hold an alias (opus, claude-opus-...).
            || ! $route->model || ! str_contains((string) $previous->model, $route->model)
            || ! $previous->finished_at?->gt(now()->subMinutes((int) config('ghost.resume.within_minutes')))) {
            return null;
        }
        $context = (int) ($previous->events()->where('type', 'usage')->latest('id')->first()?->payload['context'] ?? 0);

        return $context > 0 && $context <= (int) config('ghost.resume.max_context') ? $previous->session_id : null;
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
