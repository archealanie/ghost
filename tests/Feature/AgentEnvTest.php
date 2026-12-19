<?php

namespace Tests\Feature;

use App\Engines\CliEngine;
use Tests\TestCase;

/** An agent's CLI must not inherit Ghost's settings: a project it builds would use Ghost's database. */
class AgentEnvTest extends TestCase
{
    public function test_ghost_settings_are_removed_and_cli_keys_kept(): void
    {
        putenv('DB_DATABASE=ghost');
        putenv('DB_HOST=mysql');
        putenv('REDIS_PASSWORD=secret');
        putenv('APP_KEY=base64:abc');
        putenv('ANTHROPIC_API_KEY=sk-test');

        try {
            $env = CliEngine::agentEnv();

            foreach (['DB_DATABASE', 'DB_HOST', 'REDIS_PASSWORD', 'APP_KEY'] as $name) {
                $this->assertArrayHasKey($name, $env);
                $this->assertFalse($env[$name], "$name must be unset for the agent");
            }
            $this->assertArrayNotHasKey('ANTHROPIC_API_KEY', $env, 'CLI sign-in keys pass through');
            $this->assertArrayNotHasKey('PATH', $env);
            $this->assertSame('1', $env['GHOST_AGENT']);
        } finally {
            foreach (['DB_DATABASE', 'DB_HOST', 'REDIS_PASSWORD', 'APP_KEY', 'ANTHROPIC_API_KEY'] as $name) {
                putenv($name);
            }
        }
    }
}
