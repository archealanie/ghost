<?php

namespace App\Engines;

use Illuminate\Support\Str;

/** Drives `claude -p` with stream-json output. */
class ClaudeEngine extends CliEngine
{
    public function key(): string
    {
        return 'claude';
    }

    protected function command(EngineTask $task): array
    {
        $cmd = [
            $this->binary(), '-p', $task->prompt,
            '--output-format', 'stream-json', '--verbose',
            '--permission-mode', $task->readOnly ? 'plan' : ($this->config['permission_mode'] ?? 'acceptEdits'),
        ];

        $tools = $task->readOnly ? 'Read,Glob,Grep' : ($this->config['allowed_tools'] ?? '');
        if ($tools !== '') {
            array_push($cmd, '--allowedTools', $tools);
        }
        if ($task->systemPrompt !== '') {
            array_push($cmd, '--append-system-prompt', $task->systemPrompt);
        }
        if (! empty($this->config['model'])) {
            array_push($cmd, '--model', $this->config['model']);
        }

        return $cmd;
    }

    protected function parse(array $line): array
    {
        $events = [];

        switch ($line['type'] ?? null) {
            case 'system':
                if (($line['subtype'] ?? null) === 'init') {
                    $events[] = ['status', ['text' => 'Session started', 'model' => $line['model'] ?? null]];
                }
                break;

            case 'assistant':
                foreach ($line['message']['content'] ?? [] as $block) {
                    if (($block['type'] ?? null) === 'text' && trim($block['text'] ?? '') !== '') {
                        $events[] = ['message', ['text' => $block['text']]];
                    } elseif (($block['type'] ?? null) === 'tool_use') {
                        $events[] = $this->toolEvent($block['name'] ?? 'tool', $block['input'] ?? []);
                    }
                }
                break;

            case 'result':
                $this->finalMessage = (string) ($line['result'] ?? '');
                $this->tokensIn = (int) (($line['usage']['input_tokens'] ?? 0)
                    + ($line['usage']['cache_read_input_tokens'] ?? 0)
                    + ($line['usage']['cache_creation_input_tokens'] ?? 0));
                $this->tokensOut = (int) ($line['usage']['output_tokens'] ?? 0);
                if (! empty($line['is_error']) || ($line['subtype'] ?? 'success') !== 'success') {
                    $this->reportedFailure = true;
                    $this->error = Str::limit((string) ($line['result'] ?? $line['subtype'] ?? 'error'), 2000);
                }
                $events[] = ['usage', ['tokens_in' => $this->tokensIn, 'tokens_out' => $this->tokensOut]];
                break;
        }

        return $events;
    }

    /** @return array{0: string, 1: array} */
    private function toolEvent(string $name, array $input): array
    {
        return match ($name) {
            'Bash' => ['command', ['command' => (string) ($input['command'] ?? '')]],
            'Edit', 'Write', 'MultiEdit' => ['diff', ['files' => [['path' => (string) ($input['file_path'] ?? ''), 'kind' => $name === 'Write' ? 'write' : 'edit']]]],
            default => ['tool', ['name' => $name, 'input' => Str::limit(json_encode($input, JSON_UNESCAPED_SLASHES) ?: '', 300)]],
        };
    }
}
