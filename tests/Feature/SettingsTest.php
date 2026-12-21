<?php

namespace Tests\Feature;

use App\Models\WorkRequest;
use Tests\Support\WorkflowTestCase;

/** The Settings page changes Ghost-wide defaults; null brings the config/.env value back. */
class SettingsTest extends WorkflowTestCase
{
    public function test_settings_are_saved_applied_and_reset(): void
    {
        $default = config('ghost.default_budget_tokens');

        $this->patchJson('/api/settings', [
            'fallback_order' => ['codex', 'claude', 'gemini'],
            'gates' => ['review' => true],
            'default_budget_tokens' => 2000000,
            'agent_timeout' => 3600,
            'timezone' => 'Europe/Berlin',
        ])->assertOk()
            ->assertJsonPath('data.values.fallback_order', ['codex', 'claude', 'gemini'])
            ->assertJsonPath('data.values.gates.review', true)
            ->assertJsonPath('data.values.gates.plan', true)
            ->assertJsonPath('data.defaults.default_budget_tokens', $default);

        $this->assertSame(3600, config('ghost.agent_timeout'));
        $this->assertSame('Europe/Berlin', config('ghost.timezone'));

        // A new request takes the new defaults.
        $this->fakeAgents();
        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Fix rounding', 'type' => 'bugfix', 'phases' => ['implement'], 'suggest_git' => false])->json('data.id');
        $request = WorkRequest::find($id);
        $this->assertSame(2000000, $request->budget_tokens);
        $this->assertTrue($request->gates['review']);

        $this->patchJson('/api/settings', ['default_budget_tokens' => null, 'timezone' => null])
            ->assertJsonPath('data.values.default_budget_tokens', $default)
            ->assertJsonMissingPath('data.changed.4');
        $this->assertNotSame('Europe/Berlin', config('ghost.timezone'));
    }

    public function test_bad_values_are_refused(): void
    {
        $this->patchJson('/api/settings', ['fallback_order' => ['claude', 'claude']])->assertUnprocessable();
        $this->patchJson('/api/settings', ['fallback_order' => ['skynet']])->assertUnprocessable();
        $this->patchJson('/api/settings', ['gates' => ['deploy' => true]])->assertUnprocessable();
        $this->patchJson('/api/settings', ['agent_timeout' => 5])->assertUnprocessable();
        $this->patchJson('/api/settings', ['timezone' => 'Mars/Olympus'])->assertUnprocessable();
        $this->patchJson('/api/settings', ['commit_name' => 'Ana <ana@example.com>'])->assertUnprocessable();
        $this->patchJson('/api/settings', ['commit_name' => "Ana\nCruz"])->assertUnprocessable();
        $this->patchJson('/api/settings', ['commit_email' => 'not-an-email'])->assertUnprocessable();
    }
}
