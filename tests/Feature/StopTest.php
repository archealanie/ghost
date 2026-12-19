<?php

namespace Tests\Feature;

use App\Engines\CliEngine;
use App\Engines\EngineResult;
use App\Engines\EngineTask;
use App\Enums\RequestStatus;
use App\Enums\RunStatus;
use App\Jobs\RunWorkflowStep;
use App\Models\WorkRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Support\WorkflowTestCase;

/** Stop ends the agent and its children, dispatches nothing more, and is never a new request. */
class StopTest extends WorkflowTestCase
{
    private function startAdjustment(): int
    {
        return $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Rename the Foo label', 'type' => 'adjustment'])
            ->assertCreated()->json('data.id');
    }

    public function test_stop_words_while_a_run_is_active_return_409_and_never_create_a_request(): void
    {
        $this->fakeAgents();
        $id = $this->startAdjustment(); // waiting on the plan gate: active

        foreach (['stop please', 'Stop', '  cancel that', 'ABORT now', 'halt!', 'kill it'] as $text) {
            $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => $text])
                ->assertStatus(409)->assertJsonPath('hint', 'stop');
            // Even with queue=true: a stop word is never a request while something runs.
            $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => $text, 'queue' => true])->assertStatus(409);
        }

        $this->assertSame(1, WorkRequest::count());
        $this->assertSame(RequestStatus::NeedsApproval, WorkRequest::find($id)->status);
        $this->assertSame(['spec'], $this->steps($id));

        // Anything else while busy needs the explicit queue button.
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Also rename Baz'])->assertStatus(422);
        $this->assertSame(1, WorkRequest::count());
    }

    public function test_queued_request_waits_and_starts_only_after_the_current_one_completes(): void
    {
        $this->fakeAgents();
        $first = $this->startAdjustment();

        $second = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Also rename Baz', 'type' => 'adjustment', 'queue' => true])
            ->assertCreated()->assertJsonPath('data.status', 'waiting')->json('data.id');
        $this->assertSame([], $this->steps($second));
        $this->getJson("/api/projects/{$this->project->id}/dashboard")
            ->assertJsonPath('data.current_request.id', $first)
            ->assertJsonPath('data.waiting.0.id', $second);

        $this->approve('plan');
        $this->approve('handoff');

        $this->assertSame(RequestStatus::Completed, WorkRequest::find($first)->status);
        $this->assertSame(['spec'], $this->steps($second));
    }

    public function test_stop_never_starts_the_queued_request(): void
    {
        $this->fakeAgents();
        $first = $this->startAdjustment();
        $second = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Also rename Baz', 'type' => 'adjustment', 'queue' => true])->json('data.id');

        $this->postJson("/api/requests/$first/stop")->assertOk()->assertJsonPath('data.status', 'stopped');

        $this->assertSame(RequestStatus::Waiting, WorkRequest::find($second)->status);
        $this->assertSame([], $this->steps($second));

        // You start it yourself when you want.
        $this->postJson("/api/requests/$second/start")->assertOk();
        $this->assertSame(['spec'], $this->steps($second));
    }

    public function test_after_stop_no_step_retry_or_restart_is_dispatched(): void
    {
        $this->fakeAgents();
        $id = $this->startAdjustment();
        $request = WorkRequest::find($id);
        $queued = $request->runs()->create(['agent_id' => $request->runs()->first()->agent_id, 'step' => 'implement', 'engine' => 'claude', 'prompt' => 'x', 'status' => RunStatus::Queued]);
        $request->putState(['restart' => true]);

        $this->postJson("/api/requests/$id/stop")->assertOk();

        $this->assertSame(RunStatus::Stopped, $queued->fresh()->status);
        $this->assertTrue(WorkRequest::find($id)->stateValue('stopped'));
        $this->assertFalse(WorkRequest::find($id)->stateValue('restart'));

        // A job that was already on the queue (next step, verdict retry, engine restart) does nothing.
        $runs = WorkRequest::find($id)->runs()->count();
        RunWorkflowStep::dispatchSync($id, 'implement', 'findings');
        RunWorkflowStep::dispatchSync($id, 'review');
        $this->assertSame($runs, WorkRequest::find($id)->runs()->count());
        $this->assertSame(RequestStatus::Stopped, WorkRequest::find($id)->status);
    }

    /**
     * A real process: the "CLI" ends on Ctrl+C but leaves a background `sleep 600`, which the shell
     * started with SIGINT ignored, like a dev server or test watcher. SIGTERM to the group ends it.
     */
    public function test_stop_ends_the_cli_and_its_child_processes_within_ten_seconds(): void
    {
        $this->skipWithoutProcessControl();
        [$result, $events, $child, $took] = $this->runAndStop('sleep 600 & echo $! > "$PIDFILE"; wait');

        $this->assertTrue($result->stopped);
        $this->assertFalse($result->successful);
        $this->assertSame('SIGTERM', collect($events)->firstWhere('signal')['signal'] ?? null);
        $this->assertStringContainsString('Stopped by you (SIGTERM)', (string) $result->error);
        $this->assertFalse($this->alive($child), "child $child survived Stop");
        $this->assertLessThan(10, $took);
    }

    public function test_stop_escalates_to_sigkill_when_everything_ignores_ctrl_c_and_sigterm(): void
    {
        $this->skipWithoutProcessControl();
        [$result, $events, $child, $took] = $this->runAndStop('trap "" INT TERM; sleep 600 & echo $! > "$PIDFILE"; while true; do sleep 0.1; done');

        $this->assertTrue($result->stopped);
        $this->assertSame('SIGKILL', collect($events)->firstWhere('signal')['signal'] ?? null);
        $this->assertFalse($this->alive($child), "child $child survived Stop");
        $this->assertLessThan(10, $took);
    }

    /** @return array{0: EngineResult, 1: list<array>, 2: int, 3: float} */
    private function runAndStop(string $script): array
    {
        config(['ghost.stop_grace_seconds' => 1]);
        $pidFile = $this->dir.'/child.pid';
        $engine = new class(['script' => $script, 'pidfile' => $pidFile]) extends CliEngine
        {
            public function key(): string
            {
                return 'fake';
            }

            protected function command(EngineTask $task): array
            {
                return ['bash', '-c', 'export PIDFILE='.escapeshellarg($this->config['pidfile']).'; '.$this->config['script']];
            }

            protected function parse(array $line): array
            {
                return [];
            }
        };

        // Press Stop once the child is up (the worker polls the cache while the CLI runs).
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, fn () => Cache::put(EngineTask::stopKey(4242), true, 60));
        pcntl_alarm(1);

        $events = [];
        $start = microtime(true);
        $result = $engine->run(new EngineTask($this->dir, 'go', runId: 4242), function (string $type, array $payload) use (&$events) {
            $events[] = $payload;
        });
        $took = microtime(true) - $start;
        pcntl_signal(SIGALRM, SIG_DFL);

        $this->assertFileExists($pidFile, 'the fake CLI never started its child');

        return [$result, $events, (int) trim(File::get($pidFile)), $took];
    }

    private function alive(int $pid): bool
    {
        $stat = @file_get_contents("/proc/$pid/stat");
        if ($stat === false) {
            return false;
        }
        $state = explode(' ', trim(substr($stat, strrpos($stat, ')') + 2)))[0] ?? 'Z';

        return ! in_array($state, ['Z', 'X'], true);
    }

    private function skipWithoutProcessControl(): void
    {
        if (! function_exists('posix_kill') || ! function_exists('pcntl_alarm') || ! is_executable('/usr/bin/setsid') || ! is_dir('/proc/self')) {
            $this->markTestSkipped('Needs posix, pcntl, setsid and /proc.');
        }
    }
}
