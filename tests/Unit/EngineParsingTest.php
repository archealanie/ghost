<?php

namespace Tests\Unit;

use App\Engines\ClaudeEngine;
use App\Engines\CodexEngine;
use App\Engines\EngineTask;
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
            function ($type, $payload) use (&$events) { $events[] = [$type, $payload]; },
        );

        $this->assertTrue($result->successful);
        $this->assertSame('Done.', $result->output);
        $this->assertSame(120, $result->tokensIn);
        $this->assertSame(50, $result->tokensOut);
        $this->assertSame(['status', 'command', 'diff', 'tool', 'message', 'usage'], array_column($events, 0));
        $this->assertSame('ls', $events[1][1]['command']);

        Process::assertRan(function ($process) {
            $cmd = $process->command;

            return $cmd[0] === 'claude' && in_array('stream-json', $cmd, true)
                && in_array('--append-system-prompt', $cmd, true) && $process->path === '/tmp';
        });
    }

    public function test_claude_read_only_uses_plan_mode_and_read_tools(): void
    {
        FakeCli::fake(fn () => FakeCli::claudeStream('plan'));

        (new ClaudeEngine(config('ghost.engines.claude')))->run(new EngineTask('/tmp', 'x', readOnly: true), fn () => null);

        Process::assertRan(fn ($p) => in_array('plan', $p->command, true) && in_array('Read,Glob,Grep', $p->command, true));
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
            new EngineTask('/tmp', 'test it', readOnly: true),
            function ($type, $payload) use (&$events) { $events[] = [$type, $payload]; },
        );

        $this->assertTrue($result->successful);
        $this->assertSame('TESTS: PASS', $result->output);
        $this->assertSame(300, $result->tokensIn);
        $this->assertSame(['status', 'command', 'message', 'usage'], array_column($events, 0));
        Process::assertRan(fn ($p) => $p->command[0] === 'codex' && in_array('read-only', $p->command, true));
    }

    public function test_codex_turn_failed_marks_failure(): void
    {
        FakeCli::fake(fn () => json_encode(['type' => 'turn.failed', 'error' => ['message' => 'not logged in']])."\n");

        $result = (new CodexEngine([]))->run(new EngineTask('/tmp', 'x'), fn () => null);

        $this->assertFalse($result->successful);
        $this->assertSame('not logged in', $result->error);
    }
}
