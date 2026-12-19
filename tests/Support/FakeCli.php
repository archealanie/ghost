<?php

namespace Tests\Support;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/** Fakes the claude/codex CLIs with canned JSONL streams. */
class FakeCli
{
    public static function claudeStream(string $final, array $tools = []): string
    {
        $lines = [['type' => 'system', 'subtype' => 'init', 'model' => 'claude-test']];
        foreach ($tools as $tool) {
            $lines[] = ['type' => 'assistant', 'message' => ['content' => [$tool]]];
        }
        $lines[] = ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $final]]]];
        $lines[] = ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => $final,
            'usage' => ['input_tokens' => 100, 'cache_read_input_tokens' => 20, 'output_tokens' => 50]];

        return implode("\n", array_map('json_encode', $lines))."\n";
    }

    public static function codexStream(string $final): string
    {
        $lines = [
            ['type' => 'thread.started', 'thread_id' => 't1'],
            ['type' => 'item.completed', 'item' => ['id' => 'i1', 'type' => 'command_execution', 'command' => 'php artisan test', 'aggregated_output' => 'OK', 'exit_code' => 0, 'status' => 'completed']],
            ['type' => 'item.completed', 'item' => ['id' => 'i2', 'type' => 'agent_message', 'text' => $final]],
            ['type' => 'turn.completed', 'usage' => ['input_tokens' => 300, 'cached_input_tokens' => 0, 'output_tokens' => 40]],
        ];

        return implode("\n", array_map('json_encode', $lines))."\n";
    }

    /** Drop the `setsid -w` process-group wrapper CliEngine puts in front of the CLI. */
    public static function unwrap(array $command): array
    {
        if (($command[0] ?? null) === 'setsid') {
            $command = array_slice($command, ($command[1] ?? null) === '-w' ? 2 : 1);
        }
        // ghost-jail --rw <dir> ... -- <command>
        if (str_ends_with((string) ($command[0] ?? ''), 'ghost-jail') && ($sep = array_search('--', $command, true)) !== false) {
            $command = array_slice($command, $sep + 1);
        }

        return array_values($command);
    }

    /**
     * @param  callable(string $binary, array $command): string|null  $responder  returns stdout for the call
     */
    public static function fake(callable $responder): void
    {
        Process::fake(function (PendingProcess $process) use ($responder) {
            $command = self::unwrap((array) $process->command);
            $out = $responder($command[0] ?? '', $command);

            return Process::result(output: $out ?? '');
        });
    }
}
