<?php

namespace Tests\Unit;

use App\Engines\ClaudeEngine;
use App\Engines\CodexEngine;
use App\Engines\EngineResult;
use App\Engines\EngineTask;
use App\Engines\GeminiEngine;
use App\Engines\OpenAIEngine;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeCli;
use Tests\TestCase;

class EngineParsingTest extends TestCase
{
    public function test_claude_stream_is_normalized(): void
    {
        FakeCli::fake(fn () => FakeCli::claudeStream('Done.', [
            ['type' => 'tool_use', 'name' => 'Bash', 'input' => ['command' => 'ls']],
            ['type' => 'tool_use', 'name' => 'Edit', 'input' => ['file_path' => 'app/Foo.php']],
            ['type' => 'tool_use', 'name' => 'Grep', 'input' => ['pattern' => 'x']],
        ]));

        $events = [];
        $result = (new ClaudeEngine(config('ghost.engines.claude')))->run(
            new EngineTask('/tmp', 'do it', 'be good'),
            function ($type, $payload) use (&$events) {
                $events[] = [$type, $payload];
            },
        );

        $this->assertTrue($result->successful);
        $this->assertSame('Done.', $result->output);
        $this->assertSame(120, $result->tokensIn);
        $this->assertSame(50, $result->tokensOut);
        $this->assertSame(['status', 'command', 'diff', 'tool', 'message', 'usage'], array_column($events, 0));
        $this->assertSame('ls', $events[1][1]['command']);

        Process::assertRan(function ($process) {
            $cmd = FakeCli::unwrap($process->command);

            return $process->command[0] === 'setsid' && $cmd[0] === 'claude' && in_array('stream-json', $cmd, true)
                && in_array('--append-system-prompt', $cmd, true) && $process->path === '/tmp'
                && ($process->environment['GHOST_AGENT'] ?? null) === '1'
                && str_contains($cmd[array_search('--disallowedTools', $cmd, true) + 1], 'Bash(git commit *)');
        });
    }

    public function test_claude_read_only_denies_everything_but_read_tools(): void
    {
        FakeCli::fake(fn () => FakeCli::claudeStream('plan'));

        (new ClaudeEngine(config('ghost.engines.claude')))->run(new EngineTask('/tmp', 'x', mode: 'read', model: 'opus', resumeSession: 's1'), fn () => null);

        Process::assertRan(fn ($p) => in_array('dontAsk', $p->command, true)
            && str_starts_with($p->command[array_search('--allowedTools', $p->command, true) + 1], 'Read,Glob,Grep')
            && in_array('opus', $p->command, true) && in_array('s1', $p->command, true));
    }

    public function test_claude_edit_mode_accepts_edits(): void
    {
        FakeCli::fake(fn () => FakeCli::claudeStream('done'));

        (new ClaudeEngine(config('ghost.engines.claude')))->run(new EngineTask('/tmp', 'x', mode: 'edit'), fn () => null);

        Process::assertRan(fn ($p) => in_array('acceptEdits', $p->command, true));
    }

    public function test_gemini_stream_is_normalized(): void
    {
        $lines = [
            ['type' => 'init', 'session_id' => 'g1', 'model' => 'gemini-pro'],
            ['type' => 'message', 'role' => 'user', 'content' => 'x'],
            ['type' => 'tool_use', 'tool_name' => 'run_shell_command', 'tool_id' => 't', 'parameters' => ['command' => 'npm test']],
            ['type' => 'message', 'role' => 'assistant', 'content' => 'All ', 'delta' => true],
            ['type' => 'message', 'role' => 'assistant', 'content' => 'good', 'delta' => true],
            ['type' => 'result', 'status' => 'success', 'stats' => ['input_tokens' => 10, 'output_tokens' => 5]],
        ];
        FakeCli::fake(fn () => implode("\n", array_map('json_encode', $lines))."\n");

        $events = [];
        $result = (new GeminiEngine(config('ghost.engines.gemini')))->run(
            new EngineTask('/tmp', 'x', mode: 'read', model: 'pro'),
            function ($type, $payload) use (&$events) {
                $events[] = [$type, $payload];
            },
        );

        $this->assertTrue($result->successful);
        $this->assertSame('All good', $result->output);
        $this->assertSame('g1', $result->sessionId);
        $this->assertSame(['status', 'command', 'message', 'usage'], array_column($events, 0));
        Process::assertRan(fn ($p) => FakeCli::unwrap($p->command)[0] === 'gemini' && in_array('plan', $p->command, true) && in_array('pro', $p->command, true));
    }

    public function test_openai_engine_uses_the_responses_api(): void
    {
        Http::fake(['*/responses' => Http::response([
            'id' => 'resp_1', 'model' => 'gpt-5-mini',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'VERDICT: PASS']]]],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
        ])]);

        $result = (new OpenAIEngine(['api_key' => 'test', 'price_per_mtok' => ['in' => 1, 'out' => 10]]))
            ->run(new EngineTask('/tmp', 'review', 'you review', model: 'gpt-5-mini'), fn () => null);

        $this->assertTrue($result->successful);
        $this->assertSame('VERDICT: PASS', $result->output);
        $this->assertSame(0.002, $result->costUsd);
        Http::assertSent(fn ($r) => $r['instructions'] === 'you review' && $r['model'] === 'gpt-5-mini');
    }

    public function test_rate_limits_are_detected(): void
    {
        $this->assertTrue((new EngineResult(false, '', error: 'Error: 429 rate limit exceeded'))->isRateLimited());
        $this->assertFalse((new EngineResult(false, '', error: 'syntax error'))->isRateLimited());
    }

    public function test_claude_error_result_marks_failure(): void
    {
        FakeCli::fake(fn () => json_encode(['type' => 'result', 'subtype' => 'error_max_turns', 'is_error' => true, 'result' => 'too long'])."\n");

        $result = (new ClaudeEngine([]))->run(new EngineTask('/tmp', 'x'), fn () => null);

        $this->assertFalse($result->successful);
        $this->assertSame('too long', $result->error);
    }

    public function test_codex_stream_is_normalized(): void
    {
        FakeCli::fake(fn () => FakeCli::codexStream('TESTS: PASS'));

        $events = [];
        $result = (new CodexEngine(config('ghost.engines.codex')))->run(
            new EngineTask('/tmp', 'test it', mode: 'read', effort: 'high'),
            function ($type, $payload) use (&$events) {
                $events[] = [$type, $payload];
            },
        );

        $this->assertTrue($result->successful);
        $this->assertSame('TESTS: PASS', $result->output);
        $this->assertSame(300, $result->tokensIn);
        $this->assertSame(['status', 'command', 'message', 'usage'], array_column($events, 0));
        Process::assertRan(fn ($p) => FakeCli::unwrap($p->command)[0] === 'codex' && in_array('read-only', $p->command, true) && in_array('model_reasoning_effort="high"', $p->command, true));
    }

    public function test_codex_turn_failed_marks_failure(): void
    {
        FakeCli::fake(fn () => json_encode(['type' => 'turn.failed', 'error' => ['message' => 'not logged in']])."\n");

        $result = (new CodexEngine([]))->run(new EngineTask('/tmp', 'x'), fn () => null);

        $this->assertFalse($result->successful);
        $this->assertSame('not logged in', $result->error);
    }
}
