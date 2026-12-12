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
            // Read-only steps: only the read tools exist; anything else is denied, never prompted.
            '--permission-mode', $task->readOnly() ? 'dontAsk' : 'acceptEdits',
            '--allowedTools', $task->readOnly()
                ? ($this->config['read_tools'] ?? 'Read,Glob,Grep')
                : ($this->config['edit_tools'] ?? 'Read,Edit,Write,MultiEdit,Glob,Grep,Bash'),
        ];

        if ($task->systemPrompt !== '') {
            array_push($cmd, '--append-system-prompt', $task->systemPrompt);
        }
        if ($task->model) {
            array_push($cmd, '--model', $task->model);
        }
        if ($task->resumeSession) {
            array_push($cmd, '--resume', $task->resumeSession);
        }

        return $cmd;
    }

    protected function parse(array $line): array
    {
        $events = [];

        switch ($line['type'] ?? null) {
            case 'system':
                if (($line['subtype'] ?? null) === 'init') {
                    $this->sessionId = $line['session_id'] ?? $this->sessionId;
                    $this->model = $line['model'] ?? $this->model;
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
                $this->sessionId = $line['session_id'] ?? $this->sessionId;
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
            'Edit', 'Write', 'MultiEdit' => $this->fileEvent((string) ($input['file_path'] ?? ''), $name === 'Write' ? 'write' : 'edit'),
            default => ['tool', ['name' => $name, 'input' => Str::limit(json_encode($input, JSON_UNESCAPED_SLASHES) ?: '', 300)]],
        };
    }
}
