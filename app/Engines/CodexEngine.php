<?php

namespace App\Engines;

use Illuminate\Support\Str;

/** Drives `codex exec --json`. */
class CodexEngine extends CliEngine
{
    public function key(): string
    {
        return 'codex';
    }

    protected function command(EngineTask $task): array
    {
        $prompt = $task->systemPrompt !== ''
            ? $task->systemPrompt."\n\n---\n\n".$task->prompt
            : $task->prompt;

        $cmd = [$this->binary(), 'exec'];
        if ($task->resumeSession) {
            array_push($cmd, 'resume', $task->resumeSession);
        }
        array_push($cmd, '--json', '--skip-git-repo-check', '-C', $task->workingDirectory,
            '--sandbox', $task->readOnly() ? 'read-only' : ($this->config['edit_sandbox'] ?? 'workspace-write'));

        if ($task->model) {
            array_push($cmd, '-m', $task->model);
        }
        if ($task->effort) {
            array_push($cmd, '-c', 'model_reasoning_effort="'.$task->effort.'"');
        }
        $cmd[] = $prompt;

        return $cmd;
    }

    protected function parse(array $line): array
    {
        $type = $line['type'] ?? null;

        if ($type === 'thread.started') {
            $this->sessionId = $line['thread_id'] ?? null;

            return [['status', ['text' => 'Session started']]];
        }

        if ($type === 'turn.completed') {
            $this->tokensIn = (int) ($line['usage']['input_tokens'] ?? 0);
            $this->tokensOut = (int) ($line['usage']['output_tokens'] ?? 0);

            return [['usage', ['tokens_in' => $this->tokensIn, 'tokens_out' => $this->tokensOut]]];
        }

        if ($type === 'turn.failed' || $type === 'error') {
            $this->reportedFailure = true;
            $this->error = (string) ($line['error']['message'] ?? $line['message'] ?? 'Codex error');

            return [['error', ['text' => $this->error]]];
        }

        if ($type !== 'item.completed') {
            return [];
        }

        $item = $line['item'] ?? [];

        return match ($item['type'] ?? null) {
            'agent_message' => $this->message((string) ($item['text'] ?? '')),
            'command_execution' => [['command', [
                'command' => (string) ($item['command'] ?? ''),
                'exit_code' => $item['exit_code'] ?? null,
                'output' => Str::limit((string) ($item['aggregated_output'] ?? ''), 1500),
            ]]],
            'file_change' => [['diff', ['files' => array_map(
                fn ($c) => ['path' => (string) ($c['path'] ?? ''), 'kind' => (string) ($c['kind'] ?? 'update')],
                $item['changes'] ?? [],
            )]]],
            'mcp_tool_call', 'web_search' => [['tool', ['name' => $item['type'], 'input' => Str::limit(json_encode($item) ?: '', 300)]]],
            default => [],
        };
    }

    private function message(string $text): array
    {
        $this->finalMessage = $text;

        return trim($text) === '' ? [] : [['message', ['text' => $text]]];
    }
}
