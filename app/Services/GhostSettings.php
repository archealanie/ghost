<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ghost-wide settings you change on the Settings page. Each one overrides a config/ghost.php
 * (.env) default; removing the override brings the default back. They are applied to the config
 * when the app boots and again before every queued job, so long-running workers see a change at
 * their next step without a restart.
 */
class GhostSettings
{
    /** Setting => config key it overrides. */
    public const FIELDS = [
        'fallback_order' => 'ghost.fallback_order',
        'gates' => 'ghost.gates',
        'default_budget_tokens' => 'ghost.default_budget_tokens',
        'budget_per_story' => 'ghost.stories.budget_per_story',
        'max_stories' => 'ghost.stories.max',
        'agent_timeout' => 'ghost.agent_timeout',
        'stop_grace_seconds' => 'ghost.stop_grace_seconds',
        'timezone' => 'ghost.timezone',
        'commit_name' => 'ghost.commit_name',
        'commit_email' => 'ghost.commit_email',
    ];

    private const CACHE_KEY = 'ghost:settings';

    /** The config/.env values, taken once before any override. */
    private static ?array $defaults = null;

    /** Settings this process has put into the config. */
    private static array $applied = [];

    public function defaults(): array
    {
        return self::$defaults ??= array_map(fn (string $key) => config($key), self::FIELDS);
    }

    /** @return array<string, mixed> setting => saved value (only the ones you changed) */
    public function overrides(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('ghost_settings')->pluck('value', 'key')
                ->map(fn ($v) => json_decode((string) $v, true))->all());
        } catch (Throwable) {
            return []; // before the migration has run
        }
    }

    /** What is in force now: your value where you set one, else the default. */
    public function values(): array
    {
        $defaults = $this->defaults();
        $values = [];
        foreach (self::FIELDS as $name => $key) {
            $override = $this->overrides()[$name] ?? null;
            $values[$name] = match (true) {
                $override === null => $defaults[$name],
                $name === 'gates' => array_merge((array) $defaults[$name], (array) $override),
                default => $override,
            };
        }

        return $values;
    }

    /**
     * Put your values into the config. Only settings you changed are touched (and ones changed
     * earlier in this process and since reset go back to their default), so config set elsewhere stays.
     */
    public function apply(): void
    {
        $defaults = $this->defaults();
        $overrides = $this->overrides();
        $values = $this->values();
        foreach (array_keys(self::FIELDS) as $name) {
            if (array_key_exists($name, $overrides)) {
                config([self::FIELDS[$name] => $values[$name]]);
                self::$applied[$name] = true;
            } elseif (isset(self::$applied[$name])) {
                config([self::FIELDS[$name] => $defaults[$name]]);
                unset(self::$applied[$name]);
            }
        }
    }

    /** Save the given settings; null removes your value so the default applies again. */
    public function update(array $changes): array
    {
        foreach (array_intersect_key($changes, self::FIELDS) as $name => $value) {
            if ($value === null) {
                DB::table('ghost_settings')->where('key', $name)->delete();
            } else {
                DB::table('ghost_settings')->updateOrInsert(['key' => $name], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
            }
        }
        Cache::forget(self::CACHE_KEY);
        $this->apply();

        return $this->values();
    }
}
