<?php

namespace App\Engines;

use Closure;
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

    public function __construct(protected array $config = []) {}

    /** @return list<string> */
    abstract protected function command(EngineTask $task): array;

    /**
     * Turn one decoded JSONL line into zero or more normalized events.
     *
     * @return list<array{0: string, 1: array}>
     */
    abstract protected function parse(array $line): array;

    public function run(EngineTask $task, Closure $onEvent): EngineResult
    {
        $this->finalMessage = '';
        $this->tokensIn = $this->tokensOut = 0;
        $this->error = null;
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

        $result = Process::path($task->workingDirectory)
            ->timeout($task->timeout ?? config('ghost.agent_timeout', 1800))
            ->env(['NO_COLOR' => '1'])
            ->run($this->command($task), function (string $type, string $chunk) use (&$buffer, &$streamed, $handle) {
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

        // A process that never streamed (e.g. some fakes) still has its full output on the result.
        if (! $streamed) {
            $buffer = $result->output();
        }
        foreach (preg_split('/\r?\n/', $buffer) as $line) {
            $handle($line);
        }

        $ok = $result->successful() && ! $this->reportedFailure;

        return new EngineResult(
            successful: $ok,
            output: $this->finalMessage,
            exitCode: $result->exitCode(),
            tokensIn: $this->tokensIn,
            tokensOut: $this->tokensOut,
            error: $ok ? null : ($this->error ?? Str::limit(trim($result->errorOutput()), 2000) ?: 'Engine exited with code '.$result->exitCode()),
        );
    }

    protected function binary(): string
    {
        return $this->config['binary'] ?? $this->key();
    }
}
