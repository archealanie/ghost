<?php

namespace App\Engines;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Base for engines that drive an official agent CLI and parse its JSONL stream.
 * The CLI handles its own login; Ghost never reads or stores its credentials.
 */
abstract class CliEngine implements Engine
{
    protected string $finalMessage = '';

    protected int $tokensIn = 0;

    protected int $tokensOut = 0;

    protected ?string $error = null;

    protected bool $reportedFailure = false;

    protected ?string $sessionId = null;

    protected ?string $model = null;

    protected float $costUsd = 0.0;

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
        $this->tokensIn = $this->tokensOut = 0;
        $this->error = $this->sessionId = null;
        $this->model = $task->model;
        $this->costUsd = 0.0;
        $this->reportedFailure = false;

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

        $process = Process::path($task->workingDirectory)
            ->timeout($task->timeout ?? config('ghost.agent_timeout', 1800))
            ->env(['NO_COLOR' => '1', 'CI' => '1'])
            ->start($this->command($task), function (string $type, string $chunk) use (&$buffer, &$streamed, $handle) {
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

        // Poll so Stop from the dashboard reaches the CLI as SIGINT, like pressing Ctrl+C.
        $stopped = false;
        while ($process->running()) {
            if ($task->runId && Cache::pull(EngineTask::stopKey($task->runId))) {
                $stopped = true;
                $process->signal(SIGINT);
                break;
            }
            usleep(200_000);
        }
        $result = $process->wait();

        // A process that never streamed (e.g. some fakes) still has its full output on the result.
        if (! $streamed) {
            $buffer = $result->output();
        }
        foreach (preg_split('/\r?\n/', $buffer) as $line) {
            $handle($line);
        }

        $ok = ! $stopped && $result->successful() && ! $this->reportedFailure;

        return new EngineResult(
            successful: $ok,
            output: $this->finalMessage,
            exitCode: $result->exitCode(),
            tokensIn: $this->tokensIn,
            tokensOut: $this->tokensOut,
            error: $ok ? null : ($stopped ? 'Stopped by you' : ($this->error ?? (Str::limit(trim($result->errorOutput()), 2000) ?: 'Engine exited with code '.$result->exitCode()))),
            sessionId: $this->sessionId,
            model: $this->model,
            stopped: $stopped,
            costUsd: $this->costUsd ?: $this->priceFor($this->tokensIn, $this->tokensOut),
        );
    }

    protected function binary(): string
    {
        return $this->config['binary'] ?? $this->key();
    }

    /** Only per-token (API key) engines have a price; subscription logins cost nothing extra. */
    protected function priceFor(int $in, int $out): float
    {
        $price = $this->config['price_per_mtok'] ?? null;

        return $price ? round(($in * ($price['in'] ?? 0) + $out * ($price['out'] ?? 0)) / 1_000_000, 4) : 0.0;
    }

    /** @return array{0: string, 1: array} */
    protected function fileEvent(string $path, string $kind): array
    {
        return ['diff', ['files' => [['path' => $path, 'kind' => $kind]]]];
    }
}
