<?php

namespace App\Services;

use App\Engines\CliLogin;
use App\Engines\EngineManager;
use App\Jobs\EngineAuthJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process as SymfonyProcess;
use Throwable;

/**
 * Signs the agent CLIs in from the dashboard.
 *
 * It runs the CLI's own login command in the worker's engine-auth process and relays what the CLI prints
 * (a sign-in link, a device code) and, for Claude, the code you paste back. It never reads, copies
 * or stores the CLI's tokens: those stay in the CLI's own login volume.
 *
 * State lives in the cache so the app container (API) and the worker's engine-auth process (CLIs) share it.
 */
class EngineAuth
{
    public const STATUS_KEY = 'ghost:engine-auth';

    /** How long a sign-in may wait for you in the browser. */
    public const SESSION_MINUTES = 15;

    private const ACTIVE = ['starting', 'waiting', 'verifying'];

    public function __construct(private EngineManager $engines) {}

    /** @return list<string> engine keys that have a CLI sign-in */
    public function keys(): array
    {
        return array_values(array_filter($this->engines->keys(), fn ($k) => $this->engines->engine($k) instanceof CliLogin));
    }

    public function cli(string $key): CliLogin
    {
        if (! in_array($key, $this->keys(), true)) {
            throw new NotFoundHttpException("Engine [$key] has no CLI sign-in.");
        }

        /** @var CliLogin */
        return $this->engines->engine($key);
    }

    /** Sign-in state of every CLI engine, for the Engines screen. */
    public function overview(): array
    {
        $status = Cache::get(self::STATUS_KEY, []);

        return [
            'checked_at' => $status['checked_at'] ?? null,
            'refreshing' => (bool) Cache::get(self::STATUS_KEY.':refreshing'),
            'engines' => array_map(fn ($key) => [
                'key' => $key,
                'label' => config("ghost.engines.$key.label"),
                'logged_in' => $status['engines'][$key]['logged_in'] ?? null,
                'detail' => $status['engines'][$key]['detail'] ?? null,
                'needs_code' => $this->cli($key)->loginNeedsCode(),
                'session' => $this->session($key),
            ], $this->keys()),
        ];
    }

    /** @return array{logged_in: ?bool, detail: ?string}|null */
    public function statusFor(string $key): ?array
    {
        return Cache::get(self::STATUS_KEY)['engines'][$key] ?? null;
    }

    /** Asks the worker's engine-auth process to check every CLI's sign-in. */
    public function requestRefresh(): void
    {
        Cache::put(self::STATUS_KEY.':refreshing', true, now()->addMinutes(2));
        EngineAuthJob::dispatch('status');
    }

    /** Runs each CLI's status command. Runs in the worker's engine-auth process. */
    public function refresh(): array
    {
        $engines = Cache::get(self::STATUS_KEY, [])['engines'] ?? [];
        foreach ($this->keys() as $key) {
            $cli = $this->cli($key);
            try {
                $r = Process::timeout(30)->run($cli->statusCommand());
                $engines[$key] = $cli->parseStatus($r->exitCode() ?? 1, $r->output());
            } catch (Throwable $e) {
                $engines[$key] = ['logged_in' => false, 'detail' => Str::limit($e->getMessage(), 160)];
            }
        }
        $payload = ['checked_at' => now()->toIso8601String(), 'engines' => $engines];
        Cache::forever(self::STATUS_KEY, $payload);
        Cache::forget(self::STATUS_KEY.':refreshing');

        return $payload;
    }

    /** Public view of the current sign-in, without any internal field. */
    public function session(string $key): ?array
    {
        $s = Cache::get($this->sessionKey($key));
        if (! $s) {
            return null;
        }
        if (! in_array($s['status'], self::ACTIVE, true)) {
            return $s;
        }
        if (now()->greaterThan($s['expires_at'])) {
            $s['status'] = 'expired';
        } elseif (! empty($s['heartbeat']) && ! Cache::has($this->aliveKey($key, $s['id']))) {
            // The sign-in process is gone (e.g. the worker's engine-auth process restarted): say so instead of waiting forever.
            $s = $this->update($key, $s['id'], ['status' => 'failed', 'url' => null, 'user_code' => null,
                'error' => 'The sign-in process stopped before it finished (Ghost restarted?). Start again.']);
        } elseif ($s['status'] === 'starting' && empty($s['heartbeat']) && now()->diffInSeconds($s['started_at'], true) > 60) {
            $s = $this->update($key, $s['id'], ['status' => 'failed',
                'error' => 'The sign-in did not start. Check that the worker container is running (its engine-auth process handles sign-ins).']);
        }

        return $s;
    }

    /**
     * Starts a new sign-in; a sign-in already in progress for this engine is replaced.
     * A CLI's login command clears its current login first, so a signed-in engine needs $replace.
     */
    public function start(string $key, bool $replace = false): array
    {
        $this->cli($key);
        if (! $replace && ($this->statusFor($key)['logged_in'] ?? false)) {
            throw ValidationException::withMessages(['replace' => config("ghost.engines.$key.label").' is already signed in. Starting a new sign-in signs it out first: confirm to continue.']);
        }
        $session = [
            'id' => (string) Str::uuid(),
            'status' => 'starting',
            'url' => null,
            'user_code' => null,
            'error' => null,
            'started_at' => now()->toIso8601String(),
            'expires_at' => now()->addMinutes(self::SESSION_MINUTES)->toIso8601String(),
        ];
        $this->putSession($key, $session);
        EngineAuthJob::dispatch('login', $key, $session['id']);

        return $session;
    }

    /** Hands the code shown in the browser to the waiting CLI (picked up within a second). */
    public function submitCode(string $key, string $code): array
    {
        $session = $this->session($key);
        if (! $session || $session['status'] !== 'waiting') {
            throw ValidationException::withMessages(['code' => 'No sign-in is waiting for a code. Start again.']);
        }
        Cache::put($this->sessionKey($key).':'.$session['id'].':code', trim($code), now()->addMinutes(2));

        return $this->update($key, $session['id'], ['status' => 'verifying', 'error' => null]);
    }

    public function cancel(string $key): void
    {
        $session = $this->session($key);
        if ($session && in_array($session['status'], self::ACTIVE, true)) {
            $this->update($key, $session['id'], ['status' => 'cancelled']);
        }
    }

    public function requestLogout(string $key): void
    {
        $this->cli($key);
        Cache::put(self::STATUS_KEY.':refreshing', true, now()->addMinutes(2));
        EngineAuthJob::dispatch('logout', $key);
    }

    /** Runs in the worker's engine-auth process. */
    public function logout(string $key): void
    {
        Process::timeout(30)->run($this->cli($key)->logoutCommand());
        Cache::forget($this->sessionKey($key));
        $this->refresh();
    }

    /**
     * Drives one CLI login process until it ends, is cancelled, replaced or times out.
     * Runs detached in the worker's engine-auth process (`php artisan ghost:engine-login`).
     */
    public function runSession(string $key, string $id): void
    {
        $cli = $this->cli($key);
        $input = new InputStream;
        // BROWSER=true: there is no browser in the container; the CLI prints the link instead.
        $process = new SymfonyProcess($cli->loginCommand(), null, ['BROWSER' => 'true'], null, null);
        $process->setInput($input);
        $process->start();

        $output = '';
        $started = now();
        $deadline = now()->addMinutes(self::SESSION_MINUTES);
        $sentAt = null;
        $this->update($key, $id, ['heartbeat' => true]);

        try {
            while (true) {
                $output .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
                $clean = $this->plain($output);
                $session = Cache::get($this->sessionKey($key));
                Cache::put($this->aliveKey($key, $id), true, now()->addSeconds(15));

                if (! $session || $session['id'] !== $id || $session['status'] === 'cancelled') {
                    $process->stop(1);

                    return;
                }
                if (now()->greaterThan($deadline)) {
                    $process->stop(1);
                    $this->update($key, $id, ['status' => 'expired']);

                    return;
                }

                if ($session['status'] === 'starting' && ($found = $this->prompt($clean, $cli))) {
                    $this->update($key, $id, ['status' => 'waiting'] + $found);
                } elseif ($session['status'] === 'starting' && now()->diffInSeconds($started, true) > 45) {
                    // The CLI never showed a sign-in link: stop it and show what it printed.
                    $process->stop(1);
                    $output .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
                    $this->update($key, $id, ['status' => 'failed', 'error' => 'No sign-in link after 45 seconds. '.$this->lastLines($this->plain($output))]);

                    return;
                }

                $code = Cache::pull($this->sessionKey($key).":$id:code");
                if ($code !== null && $sentAt === null) {
                    $input->write($code."\n");
                    $sentAt = now();
                }
                // Still running well after the code went in: the CLI did not take it. Let you try again.
                if ($sentAt !== null && $process->isRunning() && now()->diffInSeconds($sentAt, true) > 20) {
                    $this->update($key, $id, ['status' => 'waiting', 'error' => 'The code was not accepted. Copy the full code from the browser and try again.']);
                    $sentAt = null;
                }

                if (! $process->isRunning()) {
                    break;
                }
                usleep(500_000);
            }

            $output .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
            $status = $this->refresh()['engines'][$key] ?? ['logged_in' => false];
            $this->update($key, $id, $status['logged_in']
                ? ['status' => 'done', 'url' => null, 'user_code' => null]
                : ['status' => 'failed', 'error' => $this->lastLines($this->plain($output))]);
        } finally {
            $input->close();
        }
    }

    /**
     * Finds the sign-in link (and device code) in what the CLI printed so far.
     *
     * @return array{url: string, user_code: ?string}|null
     */
    public function prompt(string $text, CliLogin $cli): ?array
    {
        if (! preg_match('~https://\S+~', $text, $url)) {
            return null;
        }
        $code = preg_match('~\b([A-Z0-9]{4}-[A-Z0-9]{4,6})\b~', $text, $m) ? $m[1] : null;
        // Device-code flows print the link first and the code right after: wait for both.
        if (! $cli->loginNeedsCode() && $code === null) {
            return null;
        }

        return ['url' => rtrim($url[0], '.,)'), 'user_code' => $code];
    }

    private function plain(string $text): string
    {
        return preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $text) ?? $text;
    }

    private function lastLines(string $text): ?string
    {
        // Links and codes are not kept in the error: only what the CLI said went wrong.
        $text = preg_replace('~https://\S+~', '[link]', $text) ?? $text;
        $lines = array_slice(array_filter(array_map('trim', explode("\n", $text))), -4);

        return $lines ? Str::limit(implode("\n", $lines), 400) : 'The CLI ended without signing in.';
    }

    private function update(string $key, string $id, array $changes): array
    {
        $session = Cache::get($this->sessionKey($key));
        if (! $session || $session['id'] !== $id) {
            return $session ?? [];
        }
        $session = array_merge($session, $changes);
        $this->putSession($key, $session);

        return $session;
    }

    private function putSession(string $key, array $session): void
    {
        Cache::put($this->sessionKey($key), $session, now()->addMinutes(self::SESSION_MINUTES + 10));
    }

    private function aliveKey(string $key, string $id): string
    {
        return $this->sessionKey($key).":$id:alive";
    }

    private function sessionKey(string $key): string
    {
        return "ghost:engine-login:$key";
    }
}
