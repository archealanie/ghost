<?php

namespace App\Engines;

use Illuminate\Support\Str;

/**
 * Drives `gemini -p` with stream-json output. Gemini runs on a paid API key
 * (GEMINI_API_KEY or Vertex), never a consumer Google login.
 */
class GeminiEngine extends CliEngine
{
    private string $assistant = '';

    public function key(): string
    {
        return 'gemini';
    }

    protected function command(EngineTask $task): array
    {
        $this->assistant = '';

        $prompt = $task->systemPrompt !== ''
            ? $task->systemPrompt."\n\n---\n\n".$task->prompt
            : $task->prompt;

        $cmd = [
            $this->binary(), '-p', $prompt,
            '--output-format', 'stream-json',
            // plan = read-only; auto_edit = edits allowed, shell still denied unless allowed below.
            '--approval-mode', $task->readOnly() ? 'plan' : ($this->config['edit_approval_mode'] ?? 'auto_edit'),
        ];
        if ($task->model) {
            array_push($cmd, '-m', $task->model);
        }
        if ($task->resumeSession) {
            array_push($cmd, '-r', $task->resumeSession);
        }

        return $cmd;
    }

    protected function parse(array $line): array
    {
        switch ($line['type'] ?? null) {
            case 'init':
                $this->sessionId = $line['session_id'] ?? null;
                $this->model = $line['model'] ?? $this->model;

                return [['status', ['text' => 'Session started', 'model' => $line['model'] ?? null]]];

            case 'message':
                if (($line['role'] ?? null) !== 'assistant') {
                    return [];
                }
                $text = (string) ($line['content'] ?? '');
                if (! empty($line['delta'])) {
                    $this->assistant .= $text;
                    $this->finalMessage = $this->assistant;

                    return [];
                }
                $this->finalMessage = $text;

                return trim($text) === '' ? [] : [['message', ['text' => $text]]];

            case 'tool_use':
                return [$this->toolEvent((string) ($line['tool_name'] ?? 'tool'), (array) ($line['parameters'] ?? []))];

            case 'error':
                if (($line['severity'] ?? 'error') === 'error') {
                    $this->error = (string) ($line['message'] ?? 'Gemini error');
                }

                return [['error', ['text' => (string) ($line['message'] ?? 'Gemini error')]]];

            case 'result':
                $events = [];
                if ($this->assistant !== '') {
                    $events[] = ['message', ['text' => $this->assistant]];
                    $this->assistant = '';
                }
                $stats = $line['stats'] ?? [];
                $this->tokensIn = (int) ($stats['input_tokens'] ?? 0);
                $this->tokensCached = min($this->tokensIn, (int) ($stats['cached'] ?? $stats['cached_tokens'] ?? 0));
                $this->tokensOut = (int) ($stats['output_tokens'] ?? 0);
                if (($line['status'] ?? 'success') !== 'success') {
                    $this->reportedFailure = true;
                    $this->error ??= (string) ($line['error']['message'] ?? 'Gemini run failed');
                }
                $events[] = ['usage', ['tokens_in' => $this->tokensIn, 'tokens_out' => $this->tokensOut]];

                return $events;
        }

        return [];
    }

    /** @return array{0: string, 1: array} */
    private function toolEvent(string $name, array $input): array
    {
        return match ($name) {
            'run_shell_command' => ['command', ['command' => (string) ($input['command'] ?? '')]],
            'write_file' => $this->fileEvent((string) ($input['file_path'] ?? ''), 'write'),
            'replace' => $this->fileEvent((string) ($input['file_path'] ?? ''), 'edit'),
            default => ['tool', ['name' => $name, 'input' => Str::limit(json_encode($input, JSON_UNESCAPED_SLASHES) ?: '', 300)]],
        };
    }
}
