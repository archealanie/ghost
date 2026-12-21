<?php

namespace App\Engines;

use Illuminate\Support\Str;

/** Drives `claude -p` with stream-json output. */
class ClaudeEngine extends CliEngine implements CliLogin
{
    /** Size of the conversation at the last turn: what a resumed session carries along. */
    private int $context = 0;

    public function key(): string
    {
        return 'claude';
    }

    /**
     * Claude Code's own skills (.claude/skills/ in the project, ~/.claude/skills/ in the worker): the
     * Skill tool loads one only when the model finds it fits, so unneeded skills are never read.
     */
    private function withSkills(string $tools): string
    {
        if (! ($this->config['cli_skills'] ?? true) || in_array('Skill', explode(',', $tools), true)) {
            return $tools;
        }

        return $tools.',Skill';
    }

    protected function command(EngineTask $task): array
    {
        $cmd = [
            $this->binary(), '-p', $task->prompt,
            '--output-format', 'stream-json', '--verbose',
            // Read-only steps: only the read tools exist; anything else is denied, never prompted.
            '--permission-mode', $task->readOnly() ? 'dontAsk' : 'acceptEdits',
            '--allowedTools', $this->withSkills($task->readOnly()
                ? ($this->config['read_tools'] ?? 'Read,Glob,Grep')
                : ($this->config['edit_tools'] ?? 'Read,Edit,Write,MultiEdit,Glob,Grep,Bash')),
        ];

        // Belt and braces with the worker's git shim: the user owns git, so these never run.
        array_push($cmd, '--disallowedTools', $this->config['disallowed_tools'] ?? self::gitDenyList());

        // Every shell command goes through ghost-bash-guard first (exit 2 = refused, with the reason).
        if (! $task->readOnly() && config('ghost.bash_guard', true)) {
            array_push($cmd, '--settings', json_encode(['hooks' => ['PreToolUse' => [
                ['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => 'ghost-bash-guard', 'timeout' => 10]]],
            ]]], JSON_UNESCAPED_SLASHES));
        }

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

    /** Git subcommands that change history, branches or the remote. */
    public const GIT_WRITE_COMMANDS = [
        'commit', 'push', 'pull', 'checkout', 'switch', 'branch', 'merge', 'rebase', 'reset', 'tag', 'stash',
        'cherry-pick', 'revert', 'am', 'worktree', 'update-ref', 'filter-branch', 'init', 'clean',
    ];

    public static function gitDenyList(): string
    {
        return collect(self::GIT_WRITE_COMMANDS)
            ->flatMap(fn ($c) => ["Bash(git $c)", "Bash(git $c *)"])
            ->implode(',');
    }

    protected function parse(array $line): array
    {
        $events = [];

        switch ($line['type'] ?? null) {
            case 'system':
                if (($line['subtype'] ?? null) === 'init') {
                    $this->context = 0;
                    $this->sessionId = $line['session_id'] ?? $this->sessionId;
                    $this->model = $line['model'] ?? $this->model;
                    $events[] = ['status', ['text' => 'Session started', 'model' => $line['model'] ?? null]];
                }
                break;

            case 'assistant':
                // Subagents have their own conversation; only the main one is resumed.
                if (empty($line['parent_tool_use_id']) && isset($line['message']['usage'])) {
                    $u = $line['message']['usage'];
                    $this->context = (int) (($u['input_tokens'] ?? 0) + ($u['cache_read_input_tokens'] ?? 0)
                        + ($u['cache_creation_input_tokens'] ?? 0) + ($u['output_tokens'] ?? 0));
                }
                foreach ($line['message']['content'] ?? [] as $block) {
                    if (($block['type'] ?? null) === 'text' && trim($block['text'] ?? '') !== '') {
                        $events[] = ['message', ['text' => $block['text']]];
                    } elseif (($block['type'] ?? null) === 'tool_use') {
                        $events[] = $this->toolEvent($block['name'] ?? 'tool', $block['input'] ?? []);
                    }
                }
                break;

                // Plan limits: the 5-hour session and weekly windows, account-wide.
            case 'rate_limit_event':
                $info = $line['rate_limit_info'] ?? [];
                $windows = $info['unifiedWindows'] ?? (isset($info['rateLimitType'])
                    ? [$info['rateLimitType'] => ['utilization' => $info['utilization'] ?? null, 'resetsAt' => $info['resetsAt'] ?? null, 'status' => $info['status'] ?? null]]
                    : []);
                foreach ($windows as $key => $w) {
                    $this->limits[(string) $key] = [
                        'used' => isset($w['utilization']) ? (float) $w['utilization'] : null,
                        'resets_at' => isset($w['resetsAt']) ? (int) $w['resetsAt'] : null,
                        'status' => $w['status'] ?? null,
                    ];
                }
                break;

            case 'result':
                $this->finalMessage = (string) ($line['result'] ?? '');
                $this->tokensIn = (int) (($line['usage']['input_tokens'] ?? 0)
                    + ($line['usage']['cache_read_input_tokens'] ?? 0)
                    + ($line['usage']['cache_creation_input_tokens'] ?? 0));
                $this->tokensCached = (int) ($line['usage']['cache_read_input_tokens'] ?? 0);
                $this->tokensOut = (int) ($line['usage']['output_tokens'] ?? 0);
                $this->sessionId = $line['session_id'] ?? $this->sessionId;
                if (! empty($line['is_error']) || ($line['subtype'] ?? 'success') !== 'success') {
                    $this->reportedFailure = true;
                    $this->error = Str::limit((string) ($line['result'] ?? $line['subtype'] ?? 'error'), 2000);
                }
                $events[] = ['usage', ['tokens_in' => $this->tokensIn, 'tokens_out' => $this->tokensOut, 'context' => $this->context]];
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

    public function loginCommand(): array
    {
        return [$this->binary(), 'auth', 'login', '--claudeai'];
    }

    public function logoutCommand(): array
    {
        return [$this->binary(), 'auth', 'logout'];
    }

    public function statusCommand(): array
    {
        return [$this->binary(), 'auth', 'status'];
    }

    /** `claude auth status` prints JSON: loggedIn, authMethod, and the account when signed in. */
    public function parseStatus(int $exitCode, string $output): array
    {
        $data = json_decode(trim($output), true);
        if (! is_array($data)) {
            return ['logged_in' => false, 'detail' => Str::limit(trim($output), 160) ?: null];
        }
        $loggedIn = (bool) ($data['loggedIn'] ?? false);
        $detail = $loggedIn
            ? implode(' · ', array_filter([$data['email'] ?? $data['account']['email'] ?? null, $data['subscriptionType'] ?? null, $data['authMethod'] ?? null]))
            : null;

        return ['logged_in' => $loggedIn, 'detail' => $detail ?: null];
    }

    public function loginNeedsCode(): bool
    {
        return true;
    }
}
