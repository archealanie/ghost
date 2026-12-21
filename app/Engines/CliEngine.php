<?php

namespace App\Engines;

use Closure;
use Dotenv\Dotenv;
use Illuminate\Contracts\Process\InvokedProcess as InvokedProcessContract;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * Base for engines that drive an official agent CLI and parse its JSONL stream.
 * The CLI handles its own login; Ghost never reads or stores its credentials.
 *
 * The CLI runs in its own process group (setsid) with GHOST_AGENT=1, so the worker's git shim
 * refuses history-changing git commands, and Stop can reach every child (test runners, dev
 * servers): Ctrl+C to the group, then SIGTERM, then SIGKILL.
 */
abstract class CliEngine implements Engine
{
    protected string $finalMessage = '';

    protected int $tokensIn = 0;

    /** Part of tokensIn read from the prompt cache. */
    protected int $tokensCached = 0;

    protected int $tokensOut = 0;

    protected ?string $error = null;

    protected bool $reportedFailure = false;

    protected ?string $sessionId = null;

    protected ?string $model = null;

    protected float $costUsd = 0.0;

    /** Plan usage windows the CLI reported during this run (see EngineUsage). */
    protected array $limits = [];

    public function __construct(protected array $config = []) {}

    /** @return list<string> */
    abstract protected function command(EngineTask $task): array;

    /**
     * Turn one decoded JSONL line into zero or more normalized events.
     *
     * @return list<array{0: string, 1: array}>
     */
    abstract protected function parse(array $line): array;

    public function kind(): string
    {
        return 'agent';
    }

    public function versionCommand(): ?array
    {
        return [$this->binary(), '--version'];
    }

    public function run(EngineTask $task, Closure $onEvent): EngineResult
    {
        $this->finalMessage = '';
        $this->tokensIn = $this->tokensOut = $this->tokensCached = 0;
        $this->error = $this->sessionId = null;
        $this->model = $task->model;
        $this->costUsd = 0.0;
        $this->reportedFailure = false;
        $this->limits = [];

        $buffer = '';
        $streamed = false;
        $handle = function (string $line) use ($onEvent): void {
            $line = trim($line);
            if ($line === '') {
                return;
            }
            $decoded = json_decode($line, true);
            if (! is_array($decoded)) {
                $onEvent('log', ['text' => Str::limit($line, 2000)]);

                return;
            }
            foreach ($this->parse($decoded) as [$type, $payload]) {
                $onEvent($type, $payload);
            }
        };

        // A Docker socket the agent was given (DOCKER_HOST) must be reachable through the jail.
        $socket = str_starts_with((string) ($task->env['DOCKER_HOST'] ?? ''), 'unix://') ? [substr($task->env['DOCKER_HOST'], 7)] : [];
        $command = self::jailed($this->command($task), $task->workingDirectory, $task->readOnly(), $socket);
        $grouped = (bool) config('ghost.process_group', true);
        if ($grouped) {
            // Own session and process group: the CLI's pid is the group id for signals.
            $command = ['setsid', '-w', ...$command];
        }

        $process = Process::path($task->workingDirectory)
            ->timeout($task->timeout ?? config('ghost.agent_timeout', 1800))
            ->env([...self::agentEnv(), ...$task->env])
            ->start($command, function (string $type, string $chunk) use (&$buffer, &$streamed, $handle) {
                if ($type === 'err') {
                    return;
                }
                $streamed = true;
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $handle(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                }
            });

        // Poll so Stop from the dashboard reaches the CLI like Ctrl+C, then escalates.
        $stopped = false;
        $signal = null;
        while ($process->running()) {
            if ($task->runId && Cache::pull(EngineTask::stopKey($task->runId))) {
                $stopped = true;
                $signal = $this->terminate($process, $grouped, $onEvent);
                break;
            }
            usleep(200_000);
        }
        try {
            $result = $process->wait();
            [$exitOk, $exitCode, $stdout, $stderr] = [$result->successful(), $result->exitCode(), $result->output(), $result->errorOutput()];
        } catch (ProcessSignaledException) {
            // Killed by a signal Ghost sent to the group rather than to the CLI itself.
            [$exitOk, $exitCode, $stdout, $stderr] = [false, null, $process->output(), $process->errorOutput()];
        }

        // A process that never streamed (e.g. some fakes) still has its full output on the result.
        if (! $streamed) {
            $buffer = $stdout;
        }
        foreach (preg_split('/\r?\n/', $buffer) as $line) {
            $handle($line);
        }

        if ($this->limits === []) {
            $this->collectLimits();
        }
        if ($this->limits !== []) {
            app(EngineUsage::class)->record($this->key(), $this->limits);
        }

        $ok = ! $stopped && $exitOk && ! $this->reportedFailure;

        return new EngineResult(
            successful: $ok,
            output: $this->finalMessage,
            exitCode: $exitCode,
            tokensIn: $this->tokensIn,
            tokensOut: $this->tokensOut,
            error: $ok ? null : ($stopped ? "Stopped by you ($signal)" : ($this->error ?? (Str::limit(trim($stderr), 2000) ?: 'Engine exited with code '.$exitCode))),
            sessionId: $this->sessionId,
            model: $this->model,
            stopped: $stopped,
            costUsd: $this->costUsd ?: $this->priceFor($this->tokensIn, $this->tokensOut, $this->tokensCached),
            tokensCached: $this->tokensCached,
        );
    }

    /**
     * SIGINT, wait, SIGTERM, wait, SIGKILL: each to the whole process group when there is one.
     * Returns the signal after which nothing of the run was left.
     */
    /** Ghost's own settings that an agent's process must never see. */
    private const GHOST_PREFIXES = ['APP_', 'DB_', 'REDIS_', 'MAIL_', 'AWS_', 'REVERB_', 'PUSHER_', 'SESSION_', 'CACHE_', 'QUEUE_',
        'BROADCAST_', 'LOG_', 'MEMCACHED_', 'VITE_', 'GHOST_', 'FILESYSTEM_', 'BCRYPT_', 'HOST_', 'FORWARD_', 'NIGHTWATCH_', 'PULSE_', 'TELESCOPE_'];

    /** Keys the CLIs themselves may use to sign in; these stay. */
    private const AGENT_KEEP = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'CODEX_API_KEY', 'GEMINI_API_KEY', 'GOOGLE_API_KEY', 'CLAUDE_CONFIG_DIR'];

    /**
     * The environment for an agent's CLI: Ghost's own settings removed (false unsets an inherited
     * variable). The worker container gets Ghost's .env as real environment variables, and real
     * variables beat a project's own .env: a Laravel project the agent builds would otherwise use
     * Ghost's database (its migrate:fresh dropped every Ghost table) and could read Ghost's secrets.
     *
     * @return array<string, string|false>
     */
    /**
     * Wraps an agent command in ghost-jail: the CLI and everything it runs can open only the project
     * folder (read-only on read steps), the CLI home and /tmp, and system folders read-only. See config ghost.jail.
     *
     * @param  list<string>  $command
     * @param  list<string>  $extraReadWrite  more paths the command may use (a Docker socket)
     * @return list<string>
     */
    public static function jailed(array $command, string $projectPath, bool $readOnly = false, array $extraReadWrite = []): array
    {
        $jail = config('ghost.jail', []);
        if (! ($jail['enabled'] ?? false)) {
            return $command;
        }
        $home = rtrim((string) (getenv('HOME') ?: '/home/ghost'), '/');
        $expand = fn (string $p) => $p === '~' ? $home : (str_starts_with($p, '~/') ? $home.substr($p, 1) : $p);

        $args = [$jail['binary'] ?? 'ghost-jail', $readOnly ? '--ro' : '--rw', $projectPath];
        foreach ([...$jail['read_write'] ?? [], ...$extraReadWrite] as $path) {
            array_push($args, '--rw', $expand($path));
        }
        foreach ($jail['read_only'] ?? [] as $path) {
            array_push($args, '--ro', $expand($path));
        }

        return [...$args, '--', ...$command];
    }

    public static function agentEnv(): array
    {
        $names = array_keys(getenv());
        $envFile = base_path('.env');
        if (is_readable($envFile)) {
            $names = [...$names, ...array_keys(Dotenv::parse((string) file_get_contents($envFile)))];
        }

        $env = [];
        foreach (array_unique($names) as $name) {
            if (in_array($name, self::AGENT_KEEP, true)) {
                continue;
            }
            $ours = Str::startsWith($name, self::GHOST_PREFIXES) || in_array($name, ['DB_URL', 'DATABASE_URL', 'REDIS_URL'], true);
            if ($ours) {
                $env[$name] = false;
            }
        }

        return [...$env, 'NO_COLOR' => '1', 'CI' => '1', 'GHOST_AGENT' => '1',
            // Lets Gemini read .aiw/ although git ignores it (ProjectMemory::hideFromGit). Your own Gemini settings win.
            'GEMINI_CLI_SYSTEM_DEFAULTS_PATH' => resource_path('gemini/system-defaults.json')];
    }

    protected function terminate(InvokedProcessContract $process, bool $grouped, Closure $onEvent): string
    {
        $grace = (float) config('ghost.stop_grace_seconds', 5);
        $pid = $process->id();
        // Only a real process has a group to signal; fakes in tests get the plain signal.
        $group = $grouped && $pid && $process instanceof InvokedProcess && function_exists('posix_kill') ? (int) $pid : null;

        $ended = 'SIGKILL';
        foreach (['SIGINT' => SIGINT, 'SIGTERM' => SIGTERM, 'SIGKILL' => SIGKILL] as $name => $signal) {
            // The CLI itself first, through the process object so it knows which signal ended it…
            try {
                $process->signal($signal);
            } catch (\Throwable) {
                // already gone; its children may not be
            }
            // …then everything it started.
            if ($group) {
                @posix_kill(-$group, $signal);
            }
            if ($this->waitUntilGone($process, $group, $signal === SIGKILL ? 2.0 : $grace)) {
                $ended = $name;
                break;
            }
        }

        $onEvent('status', [
            'text' => "Stopped by you: {$ended} ended the agent".($group ? ' and its child processes' : ''),
            'signal' => $ended,
            'tone' => 'red',
        ]);

        return $ended;
    }

    private function waitUntilGone(InvokedProcessContract $process, ?int $group, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        do {
            if (! $process->running() && ($group === null || ! self::groupAlive($group))) {
                return true;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return ! $process->running() && ($group === null || ! self::groupAlive($group));
    }

    /** Any live (non-zombie) process left in the group. Reads /proc; falls back to kill(-pgid, 0). */
    public static function groupAlive(int $pgid): bool
    {
        if (! is_dir('/proc/self')) {
            return function_exists('posix_kill') && @posix_kill(-$pgid, 0);
        }
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            $stat = @file_get_contents($file);
            // pid (comm) state ppid pgrp ...; comm may contain spaces, so split after the last ")".
            if ($stat === false || ($p = strrpos($stat, ')')) === false) {
                continue;
            }
            $fields = explode(' ', trim(substr($stat, $p + 2)));
            if ((int) ($fields[2] ?? 0) === $pgid && ($fields[0] ?? 'Z') !== 'Z' && ($fields[0] ?? 'X') !== 'X') {
                return true;
            }
        }

        return false;
    }

    /** Plan limits the CLI did not stream on stdout, read from wherever it keeps them. */
    protected function collectLimits(): void {}

    protected function binary(): string
    {
        return $this->config['binary'] ?? $this->key();
    }

    /** Only per-token (API key) engines have a price; subscription logins cost nothing extra. */
    protected function priceFor(int $in, int $out, int $cached = 0): float
    {
        $price = $this->config['price_per_mtok'] ?? null;
        $weight = (float) config('ghost.cached_token_weight', 0.1);

        return $price ? round((($in - $cached + $cached * $weight) * ($price['in'] ?? 0) + $out * ($price['out'] ?? 0)) / 1_000_000, 4) : 0.0;
    }

    /** @return array{0: string, 1: array} */
    protected function fileEvent(string $path, string $kind): array
    {
        return ['diff', ['files' => [['path' => $path, 'kind' => $kind]]]];
    }
}
