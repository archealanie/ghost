<?php

namespace Tests\Feature;

use App\Engines\ClaudeEngine;
use App\Engines\CodexEngine;
use App\Jobs\EngineAuthJob;
use App\Services\EngineAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeCli;
use Tests\TestCase;

class EngineAuthTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/ghost-auth-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** A stand-in for a CLI's login command: prints what the real one prints, then does $body. */
    private function fakeLoginBinary(string $engine, string $body): void
    {
        $path = "{$this->dir}/$engine";
        File::put($path, "#!/bin/sh\n$body\n");
        chmod($path, 0755);
        config(["ghost.engines.$engine.binary" => $path]);
    }

    public function test_it_lists_only_engines_with_a_cli_sign_in(): void
    {
        $this->getJson('/api/engines/auth')
            ->assertOk()
            ->assertJsonPath('data.engines.0.key', 'claude')
            ->assertJsonPath('data.engines.0.needs_code', true)
            ->assertJsonPath('data.engines.1.key', 'codex')
            ->assertJsonPath('data.engines.1.needs_code', false)
            ->assertJsonCount(2, 'data.engines');
    }

    public function test_sign_in_and_checks_run_on_the_engine_auth_queue(): void
    {
        Queue::fake();

        $this->postJson('/api/engines/claude/login')->assertStatus(202)->assertJsonPath('data.status', 'starting');
        $this->postJson('/api/engines/auth/refresh')->assertStatus(202)->assertJsonPath('data.refreshing', true);
        $this->postJson('/api/engines/codex/logout')->assertStatus(202);

        Queue::assertPushedOn('engine-auth', EngineAuthJob::class, fn ($job) => $job->action === 'login' && $job->engine === 'claude');
        Queue::assertPushedOn('engine-auth', EngineAuthJob::class, fn ($job) => $job->action === 'status');
        Queue::assertPushedOn('engine-auth', EngineAuthJob::class, fn ($job) => $job->action === 'logout' && $job->engine === 'codex');
    }

    public function test_a_signed_in_engine_is_only_signed_in_again_when_you_confirm(): void
    {
        Queue::fake();
        Cache::forever(EngineAuth::STATUS_KEY, ['checked_at' => now()->toIso8601String(), 'engines' => ['codex' => ['logged_in' => true, 'detail' => null]]]);

        // The CLI's login command clears the current login: never start it by accident.
        $this->postJson('/api/engines/codex/login')->assertUnprocessable()->assertJsonValidationErrors('replace');
        Queue::assertNothingPushed();

        $this->postJson('/api/engines/codex/login', ['replace' => true])->assertStatus(202);
        Queue::assertPushed(EngineAuthJob::class, fn ($job) => $job->action === 'login');
    }

    public function test_engines_without_a_cli_sign_in_are_not_found(): void
    {
        $this->postJson('/api/engines/gemini/login')->assertNotFound();
        $this->postJson('/api/engines/nope/login')->assertNotFound();
    }

    public function test_a_code_is_refused_when_no_sign_in_is_waiting(): void
    {
        $this->postJson('/api/engines/claude/login/code', ['code' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->postJson('/api/engines/claude/login/code', ['code' => 'has spaces'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_claude_sign_in_relays_the_link_and_hands_the_pasted_code_to_the_cli(): void
    {
        Queue::fake();
        $received = "{$this->dir}/received";
        $this->fakeLoginBinary('claude', implode("\n", [
            'echo "Opening browser to sign in…"',
            'echo "If the browser didn\'t open, visit:"',
            'echo "https://claude.ai/oauth/authorize?state=abc"',
            'printf "Paste code here if prompted > "',
            'read code',
            "echo \"\$code\" > $received",
        ]));
        // `claude auth status` after the login process ends.
        FakeCli::fake(fn ($bin, $cmd) => in_array('status', $cmd, true) && str_ends_with($bin, 'claude')
            ? json_encode(['loggedIn' => true, 'authMethod' => 'claude.ai', 'email' => 'dev@example.com'])
            : '');

        $session = $this->postJson('/api/engines/claude/login')->json('data');
        $auth = app(EngineAuth::class);
        // The code you paste arrives while the CLI waits (here: queued before it starts reading).
        Cache::put("ghost:engine-login:claude:{$session['id']}:code", 'the-code#123', 60);

        $auth->runSession('claude', $session['id']);

        $this->assertSame("the-code#123\n", File::get($received));
        $this->getJson('/api/engines/auth')
            ->assertJsonPath('data.engines.0.logged_in', true)
            ->assertJsonPath('data.engines.0.detail', 'dev@example.com · claude.ai')
            ->assertJsonPath('data.engines.0.session.status', 'done');
        $this->getJson('/api/engines')->assertJsonPath('data.0.login.logged_in', true);
    }

    public function test_codex_device_sign_in_shows_the_link_and_code(): void
    {
        Queue::fake();
        $this->fakeLoginBinary('codex', implode("\n", [
            'printf "1. Open this link\n   \033[94mhttps://auth.openai.com/codex/device\033[0m\n"',
            'printf "2. Enter this one-time code\n   \033[94mABCD-EF123\033[0m\n"',
            'sleep 1',
            'exit 1',
        ]));
        Process::fake(fn () => Process::result(output: "Not logged in\n", exitCode: 1));

        $session = app(EngineAuth::class)->start('codex');
        app(EngineAuth::class)->runSession('codex', $session['id']);

        // The CLI gave up (exit 1, still signed out): the link and code it showed were relayed first.
        $s = app(EngineAuth::class)->session('codex');
        $this->assertSame('failed', $s['status']);
        $this->assertSame('https://auth.openai.com/codex/device', $s['url']);
        $this->assertSame('ABCD-EF123', $s['user_code']);
        $this->assertStringNotContainsString('https://', $s['error']);
    }

    public function test_a_cancelled_sign_in_stops_the_cli(): void
    {
        Queue::fake();
        $this->fakeLoginBinary('claude', 'echo "https://claude.ai/oauth/authorize?x=1"; sleep 30');
        $auth = app(EngineAuth::class);
        $session = $auth->start('claude');
        $auth->cancel('claude');

        $started = microtime(true);
        $auth->runSession('claude', $session['id']);

        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertSame('cancelled', $auth->session('claude')['status']);
    }

    public function test_a_sign_in_whose_process_died_is_reported_as_failed(): void
    {
        Queue::fake();
        $this->fakeLoginBinary('codex', 'printf "https://auth.openai.com/codex/device\nABCD-EF123\n"; exit 1');
        Process::fake(fn () => Process::result(output: 'Not logged in', exitCode: 1));
        $auth = app(EngineAuth::class);
        $session = $auth->start('codex');

        // Simulate a container restart: the session was waiting, then its process stopped beating.
        Cache::put('ghost:engine-login:codex', ['heartbeat' => true, 'status' => 'waiting'] + $session, 600);
        $this->assertSame('failed', $auth->session('codex')['status']);
        $this->assertStringContainsString('stopped before it finished', $auth->session('codex')['error']);
    }

    public function test_a_sign_in_that_never_starts_is_reported_as_failed(): void
    {
        Queue::fake();
        $auth = app(EngineAuth::class);
        $auth->start('codex');
        $this->assertSame('starting', $auth->session('codex')['status']);

        $this->travel(61)->seconds();

        $this->assertSame('failed', $auth->session('codex')['status']);
        $this->assertStringContainsString('engine-auth', $auth->session('codex')['error']);
    }

    public function test_status_parsing(): void
    {
        $claude = new ClaudeEngine(['binary' => 'claude']);
        $this->assertSame(['logged_in' => false, 'detail' => null], $claude->parseStatus(0, json_encode(['loggedIn' => false, 'authMethod' => 'none'])));
        $this->assertTrue($claude->parseStatus(0, json_encode(['loggedIn' => true, 'subscriptionType' => 'max']))['logged_in']);

        $codex = new CodexEngine(['binary' => 'codex']);
        $this->assertSame(['logged_in' => false, 'detail' => null], $codex->parseStatus(1, "Not logged in\n"));
        $this->assertSame(['logged_in' => true, 'detail' => 'Logged in using ChatGPT'], $codex->parseStatus(0, "Logged in using ChatGPT\n"));
    }
}
