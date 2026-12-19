<?php

namespace Tests\Feature;

use App\Engines\ClaudeEngine;
use App\Engines\CodexEngine;
use App\Engines\EngineTask;
use App\Engines\EngineUsage;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Agent;
use App\Models\Project;
use Database\Seeders\AgentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeCli;
use Tests\TestCase;

class EngineUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->travelTo('2026-12-13 15:00:00');
    }

    private function claudeStreamWithLimits(int $sessionReset, int $weekReset): string
    {
        $limits = json_encode(['type' => 'rate_limit_event', 'rate_limit_info' => [
            'status' => 'allowed', 'rateLimitType' => 'five_hour', 'resetsAt' => $sessionReset,
            'unifiedWindows' => [
                'five_hour' => ['utilization' => 0.28, 'resetsAt' => $sessionReset, 'status' => 'allowed'],
                'seven_day' => ['utilization' => 0.54, 'resetsAt' => $weekReset, 'status' => 'allowed'],
            ],
        ]]);

        return $limits."\n".FakeCli::claudeStream('Done.');
    }

    private function agentRun(string $engine, int $tokens, string $at): void
    {
        $this->seed(AgentSeeder::class);
        $project = Project::firstOrCreate(['path' => '/tmp/usage'], ['name' => 'usage', 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => []]);
        $request = $project->workRequests()->create([
            'type' => RequestType::Feature, 'workflow' => 'feature', 'title' => 't', 'body' => 'b',
            'engine_mode' => 'auto', 'status' => RequestStatus::Completed,
        ]);
        $run = $request->runs()->create(['agent_id' => Agent::first()->id, 'step' => 'implement', 'prompt' => 'p', 'engine' => $engine, 'tokens_in' => $tokens, 'tokens_out' => 0]);
        $run->forceFill(['created_at' => $at])->save();
    }

    public function test_claude_plan_limits_are_recorded_from_the_stream(): void
    {
        $session = now()->addHours(2)->timestamp;
        $week = now()->addDays(3)->timestamp;
        FakeCli::fake(fn () => $this->claudeStreamWithLimits($session, $week));

        $events = [];
        (new ClaudeEngine(config('ghost.engines.claude')))->run(new EngineTask('/tmp', 'x'), function ($type) use (&$events) {
            $events[] = $type;
        });

        // Limits are not a feed event: they go to the Engines screen only.
        $this->assertNotContains('rate_limit', $events);

        // Ghost's own use in each window: 3h ago is inside the session window (started 3h ago), 2 days ago only in the week.
        $this->agentRun('claude', 1000, '2026-12-13 12:30:00');
        $this->agentRun('claude', 500, '2026-12-11 15:00:00');
        $this->agentRun('codex', 9999, '2026-12-13 14:00:00');

        $usage = app(EngineUsage::class)->summary('claude');
        $this->assertSame(now()->toIso8601String(), $usage['updated_at']);
        [$five, $seven] = $usage['windows'];
        $this->assertSame(['five_hour', 28.0, 1, 1000], [$five['key'], $five['used_pct'], $five['runs'], $five['tokens']]);
        $this->assertSame(['seven_day', 54.0, 2, 1500], [$seven['key'], $seven['used_pct'], $seven['runs'], $seven['tokens']]);
        $this->assertSame(now()->addHours(2)->toIso8601String(), $five['resets_at']);

        $this->getJson('/api/engines')
            ->assertJsonPath('data.0.usage.windows.0.used_pct', 28)
            ->assertJsonPath('data.2.usage', null); // Gemini: API key, monthly cap instead
    }

    public function test_a_window_that_already_reset_drops_the_old_percentage(): void
    {
        app(EngineUsage::class)->record('claude', ['five_hour' => ['used' => 0.9, 'resets_at' => now()->subMinute()->timestamp, 'status' => 'allowed']]);

        $five = app(EngineUsage::class)->summary('claude')['windows'][0];

        $this->assertNull($five['used_pct']);
        $this->assertNull($five['resets_at']);
    }

    public function test_codex_rate_limits_are_recorded_when_streamed(): void
    {
        FakeCli::fake(fn () => json_encode(['type' => 'token_count', 'rate_limits' => [
            'primary' => ['used_percent' => 12.5, 'window_minutes' => 300, 'resets_in_seconds' => 3600],
            'secondary' => ['used_percent' => 40, 'window_minutes' => 10080, 'resets_at' => now()->addDays(2)->timestamp],
        ]])."\n".FakeCli::codexStream('ok'));

        (new CodexEngine(config('ghost.engines.codex')))->run(new EngineTask('/tmp', 'x'), fn () => null);

        [$five, $seven] = app(EngineUsage::class)->summary('codex')['windows'];
        $this->assertSame([12.5, now()->addHour()->toIso8601String()], [$five['used_pct'], $five['resets_at']]);
        $this->assertSame(40.0, $seven['used_pct']);
    }

    public function test_codex_limits_come_from_its_session_log_when_not_streamed(): void
    {
        // codex exec --json streams no limits; Codex logs them in $CODEX_HOME/sessions per session.
        $home = sys_get_temp_dir().'/codex-home-'.uniqid();
        mkdir("$home/sessions/2026/12/13", 0777, true);
        $resets = now()->addDays(20)->timestamp;
        file_put_contents("$home/sessions/2026/12/13/rollout-2026-12-13T14-00-00-t1.jsonl", implode("\n", [
            json_encode(['type' => 'session_meta', 'payload' => ['id' => 't1']]),
            json_encode(['type' => 'event_msg', 'payload' => ['type' => 'token_count', 'rate_limits' => [
                'primary' => ['used_percent' => 19.0, 'window_minutes' => 43200, 'resets_at' => $resets], 'secondary' => null,
            ]]]),
        ])."\n");
        putenv("CODEX_HOME=$home");

        try {
            $this->agentRun('codex', 500, '2026-12-05 10:00:00');
            FakeCli::fake(fn () => FakeCli::codexStream('ok'));
            (new CodexEngine(config('ghost.engines.codex')))->run(new EngineTask('/tmp', 'x'), fn () => null);

            $windows = app(EngineUsage::class)->summary('codex')['windows'];
            // A free plan has one 30-day window: no empty 5-hour or weekly rows.
            $this->assertSame(['thirty_day'], array_column($windows, 'key'));
            $this->assertSame(19.0, $windows[0]['used_pct']);
            $this->assertSame(720, (int) $windows[0]['hours']);
            // Ghost's own Codex use counts across the whole 30-day window, not just the last 5 hours.
            $this->assertSame(1, $windows[0]['runs']);
        } finally {
            putenv('CODEX_HOME');
            exec('rm -rf '.escapeshellarg($home));
        }
    }
}
