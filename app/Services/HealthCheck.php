<?php

namespace App\Services;

use App\Engines\EngineManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks each engine from the worker container: CLI present and its version, API key set.
 * It never reads CLI login files; a missing login shows up as an engine error on first use.
 */
class HealthCheck
{
    public const CACHE_KEY = 'ghost:health';

    public function __construct(private EngineManager $engines) {}

    public function run(): array
    {
        $results = [];
        foreach ($this->engines->keys() as $key) {
            $config = config("ghost.engines.$key");
            $entry = ['key' => $key, 'label' => $config['label'], 'enabled' => (bool) $config['enabled'], 'ok' => false, 'version' => null, 'detail' => null];

            try {
                $cmd = $this->engines->engine($key)->versionCommand();
                if ($cmd === null) {
                    $entry['ok'] = filled($config['api_key'] ?? null);
                    $entry['detail'] = $entry['ok'] ? 'API key set' : 'OPENAI_API_KEY not set';
                } else {
                    $r = Process::timeout(20)->run($cmd);
                    $entry['ok'] = $r->successful();
                    $entry['version'] = $r->successful() ? Str::limit(trim($r->output()), 60) : null;
                    $entry['detail'] = $r->successful()
                        ? ($config['auth'] === 'API key' && ! $config['enabled'] ? 'installed, API key not set' : 'installed')
                        : 'not found in the worker image';
                }
            } catch (Throwable $e) {
                $entry['detail'] = Str::limit($e->getMessage(), 200);
            }
            $results[] = $entry;
        }

        $git = Process::timeout(10)->run(['git', '--version']);
        $payload = [
            'checked_at' => now()->toIso8601String(),
            'engines' => $results,
            'git' => $git->successful() ? trim($git->output()) : null,
        ];
        Cache::forever(self::CACHE_KEY, $payload);

        return $payload;
    }

    public function last(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }
}
