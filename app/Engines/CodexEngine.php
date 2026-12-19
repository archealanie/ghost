<?php

namespace App\Engines;

use Illuminate\Support\Str;

/** Drives `codex exec --json`. */
class CodexEngine extends CliEngine implements CliLogin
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
        array_push($cmd, '--json', '--skip-git-repo-check', '-C', $task->workingDirectory, '--sandbox', $this->sandbox($task));

        if ($task->model) {
            array_push($cmd, '-m', $task->model);
        }
        if ($task->effort) {
            array_push($cmd, '-c', 'model_reasoning_effort="'.$task->effort.'"');
        }
        foreach ($task->images as $image) {
            $cmd[] = '--image='.$image; // one value each: a bare -i takes every following argument
        }
        $cmd[] = $prompt;

        return $cmd;
    }

    /**
     * Codex's own sandbox (bubblewrap) cannot start inside ghost-jail, because Landlock forbids the
     * mounts it needs. In the jail it is off: the jail limits files instead (project read-only on
     * read steps, read-write on edit steps) and, unlike Codex's sandbox, also hides other projects.
     */
    private function sandbox(EngineTask $task): string
    {
        if (config('ghost.jail.enabled')) {
            return 'danger-full-access';
        }

        return $task->readOnly() ? 'read-only' : ($this->config['edit_sandbox'] ?? 'workspace-write');
    }

    protected function parse(array $line): array
    {
        $type = $line['type'] ?? null;

        if ($type === 'thread.started') {
            $this->sessionId = $line['thread_id'] ?? null;

            return [['status', ['text' => 'Session started']]];
        }

        // Plan limits, when this Codex version streams them on stdout (exec --json usually does not;
        // see collectLimits for the session log).
        $rateLimits = $line['rate_limits'] ?? $line['usage']['rate_limits'] ?? $line['msg']['rate_limits'] ?? null;
        if (is_array($rateLimits)) {
            $this->recordRateLimits($rateLimits);
        }

        if ($type === 'turn.completed') {
            $this->tokensIn = (int) ($line['usage']['input_tokens'] ?? 0);
            // Codex counts cached input inside input_tokens.
            $this->tokensCached = min($this->tokensIn, (int) ($line['usage']['cached_input_tokens'] ?? 0));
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

    /** Device-code sign-in: works without a browser in the container. */
    public function loginCommand(): array
    {
        return [$this->binary(), 'login', '--device-auth'];
    }

    public function logoutCommand(): array
    {
        return [$this->binary(), 'logout'];
    }

    public function statusCommand(): array
    {
        return [$this->binary(), 'login', 'status'];
    }

    /** `codex login status` exits 0 and prints how it is signed in, or exits 1 with "Not logged in". */
    public function parseStatus(int $exitCode, string $output): array
    {
        $line = Str::limit(trim(strtok(trim($output), "\n") ?: ''), 160);

        return ['logged_in' => $exitCode === 0, 'detail' => $exitCode === 0 ? ($line ?: null) : null];
    }

    public function loginNeedsCode(): bool
    {
        return false;
    }

    /**
     * `codex exec --json` does not stream plan limits; Codex writes them to its own session log
     * ($CODEX_HOME/sessions/YYYY/MM/DD/rollout-*-<session id>.jsonl) in token_count events.
     * Only that log is read; auth files are never opened.
     */
    protected function collectLimits(): void
    {
        $rateLimits = self::limitsFromSessionLog($this->sessionId);
        if ($rateLimits) {
            $this->recordRateLimits($rateLimits);
        }
    }

    /** The last rate_limits block in a session log; with no session id, in the newest log. */
    public static function limitsFromSessionLog(?string $sessionId = null): ?array
    {
        $home = rtrim((string) (getenv('CODEX_HOME') ?: rtrim((string) (getenv('HOME') ?: '/home/ghost'), '/').'/.codex'), '/');
        $pattern = $sessionId && preg_match('/^[A-Za-z0-9-]+$/', $sessionId)
            ? "$home/sessions/*/*/*/rollout-*$sessionId.jsonl"
            : "$home/sessions/*/*/*/rollout-*.jsonl";
        $files = glob($pattern) ?: [];
        if ($files === []) {
            return null;
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        // Read only the tail: token_count events come after every turn, so the last one is near the end.
        $handle = @fopen($files[0], 'r');
        if (! $handle) {
            return null;
        }
        $size = filesize($files[0]) ?: 0;
        fseek($handle, max(0, $size - 524288));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        foreach (array_reverse(preg_split('/\r\n|\r|\n/', $tail) ?: []) as $line) {
            if (! str_contains($line, '"rate_limits"')) {
                continue;
            }
            $event = json_decode($line, true);
            $limits = $event['payload']['rate_limits'] ?? $event['rate_limits'] ?? $event['msg']['rate_limits'] ?? null;
            if (is_array($limits)) {
                return $limits;
            }
        }

        return null;
    }

    /** Codex windows by length: 5 hours, a week, or (free plan) 30 days. */
    private function recordRateLimits(array $rateLimits): void
    {
        foreach (['primary' => 'five_hour', 'secondary' => 'seven_day'] as $slot => $fallback) {
            $w = $rateLimits[$slot] ?? null;
            if (! is_array($w) || ! isset($w['used_percent'])) {
                continue;
            }
            $minutes = (int) ($w['window_minutes'] ?? 0);
            $key = match (true) {
                $minutes === 300 => 'five_hour',
                $minutes === 10080 => 'seven_day',
                $minutes === 43200 => 'thirty_day',
                $minutes > 0 => 'window_'.$minutes.'m',
                default => $fallback,
            };
            $resets = $w['resets_at'] ?? (isset($w['resets_in_seconds']) ? now()->timestamp + (int) $w['resets_in_seconds'] : null);
            $this->limits[$key] = [
                'used' => ((float) $w['used_percent']) / 100,
                'resets_at' => $resets !== null ? (int) $resets : null,
                'status' => ! empty($rateLimits['rate_limit_reached_type']) ? 'rejected' : null,
                'minutes' => $minutes ?: null,
            ];
        }
    }
}
