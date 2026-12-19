<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunningRequestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_lists_every_request_in_flight_across_projects_and_each_can_be_stopped(): void
    {
        $a = Project::create(['path' => '/tmp/a', 'name' => 'alpha', 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => []]);
        $b = Project::create(['path' => '/tmp/b', 'name' => 'beta', 'kind' => 'brownfield', 'default_engine' => 'claude', 'stack' => []]);
        $make = fn (Project $p, string $title, RequestStatus $status) => $p->workRequests()->create([
            'type' => RequestType::Adjustment, 'workflow' => 'adjustment', 'title' => $title, 'body' => $title,
            'engine_mode' => 'auto', 'status' => $status,
        ]);
        $running = $make($a, 'running one', RequestStatus::Running);
        $make($b, 'waiting one', RequestStatus::NeedsApproval);
        $make($a, 'finished one', RequestStatus::Completed);
        $make($b, 'failed one', RequestStatus::Failed);

        $this->getJson('/api/requests?status=active')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'waiting one')
            ->assertJsonPath('data.0.project.name', 'beta')
            ->assertJsonPath('data.1.title', 'running one');

        $this->postJson("/api/requests/{$running->id}/stop")->assertOk()->assertJsonPath('data.status', 'stopped');

        $this->getJson('/api/requests?status=active')->assertJsonCount(1, 'data');
    }
}
